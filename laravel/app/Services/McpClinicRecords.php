<?php

namespace App\Services;

use App\Http\Requests\StoreBranchRequest;
use App\Http\Requests\StoreCmsArticleRequest;
use App\Http\Requests\StoreCmsOnboardingSlideRequest;
use App\Http\Requests\StoreCmsPromotionRequest;
use App\Http\Requests\StoreCmsSliderRequest;
use App\Http\Requests\StoreCmsVideoRequest;
use App\Http\Requests\StoreDoctorRequest;
use App\Http\Requests\StoreLoyaltyRewardRequest;
use App\Http\Requests\StorePlatoCalendarRequest;
use App\Models\Branch;
use App\Models\CmsArticle;
use App\Models\CmsArticleCategory;
use App\Models\CmsClinicInfo;
use App\Models\CmsLegalPage;
use App\Models\CmsOnboardingSlide;
use App\Models\CmsPromotion;
use App\Models\CmsServicePackage;
use App\Models\CmsSlider;
use App\Models\CmsVideo;
use App\Models\Doctor;
use App\Models\LoyaltyRedemption;
use App\Models\LoyaltyReward;
use App\Models\NotificationLog;
use App\Models\Patient;
use App\Models\PlatoCalendar;
use App\Models\User;
use App\Models\UserVoucher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class McpClinicRecords
{
    public function tools(): array
    {
        $resource = ['type' => 'string', 'enum' => array_keys($this->resources())];
        $id = ['type' => 'integer', 'minimum' => 1];

        return [
            $this->tool('describe_clinic_records', 'Get the supported operations and fields for clinic and mobile CMS records.', ['resource' => $resource]),
            $this->tool('list_clinic_records', 'List clinic setup, mobile CMS, loyalty, voucher and notification records. Use id to read one record.', [
                'resource' => $resource, 'id' => $id,
                'page' => $id, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ], ['resource']),
            $this->tool('save_clinic_record', 'Create or update a supported clinic or mobile CMS record. Call describe_clinic_records for valid fields. Omit id to create; pass id to update only the supplied fields.', [
                'resource' => $resource, 'id' => $id,
                'values' => ['type' => 'object', 'description' => 'Fields and values listed by describe_clinic_records.'],
            ], ['resource', 'values'], false),
            $this->tool('delete_clinic_record', 'Permanently delete a record where describe_clinic_records lists delete. Confirm the exact record with the admin before calling.', [
                'resource' => $resource, 'id' => $id,
            ], ['resource', 'id'], false, true),
        ];
    }

    public function call(string $name, array $arguments): ?array
    {
        if (! in_array($name, ['describe_clinic_records', 'list_clinic_records', 'save_clinic_record', 'delete_clinic_record'], true)) {
            return null;
        }

        $data = Validator::make($arguments, [
            'resource' => [$name === 'describe_clinic_records' ? 'sometimes' : 'required', 'string', Rule::in(array_keys($this->resources()))],
            'id' => [$name === 'delete_clinic_record' ? 'required' : 'sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'limit' => ['sometimes', 'integer', 'between:1,50'],
            'values' => [$name === 'save_clinic_record' ? 'required' : 'sometimes', 'array', 'min:1'],
        ])->validate();

        if ($name === 'describe_clinic_records') {
            $resources = isset($data['resource']) ? Arr::only($this->resources(), [$data['resource']]) : $this->resources();

            return ['resources' => array_map(fn (array $resource) => [
                'operations' => array_keys(array_filter([
                    'list' => true,
                    'update' => isset($resource['rules']),
                    'create' => $resource['create'] ?? isset($resource['rules']),
                    'delete' => $resource['delete'] ?? false,
                ])),
                'fields' => array_map(fn (array $rules) => implode(', ', $rules), $resource['rules'] ?? []),
            ], $resources)];
        }

        $resource = $this->resources()[$data['resource']];
        $query = $resource['model']::query();
        $record = isset($data['id']) ? $query->findOrFail($data['id']) : null;

        return match ($name) {
            'list_clinic_records' => $record
                ? ['record' => $record->only($resource['columns'])]
                : ['records' => $query->orderByDesc('id')->paginate($data['limit'] ?? 25, $resource['columns'], 'page', $data['page'] ?? 1)->toArray()],
            'save_clinic_record' => $this->save($resource, $record, $data['values']),
            'delete_clinic_record' => $this->delete($resource, $record),
        };
    }

    private function resources(): array
    {
        return [
            'branches' => [
                'model' => Branch::class,
                'columns' => ['id', 'name', 'address', 'phone', 'email', 'whatsapp_number', 'operating_hours', 'google_maps_link', 'plato_facility_id', 'is_active', 'is_visible_in_app'],
                'rules' => Arr::except((new StoreBranchRequest)->rules(), ['image']),
                'unique' => 'plato_facility_id',
            ],
            'doctors' => [
                'model' => Doctor::class,
                'columns' => ['id', 'name', 'branch_id', 'specialty', 'qualifications', 'bio', 'plato_facility_id', 'is_active', 'is_visible_in_app'],
                'rules' => Arr::except((new StoreDoctorRequest)->rules(), ['photo']),
                'unique' => 'plato_facility_id',
            ],
            'calendars' => [
                'model' => PlatoCalendar::class,
                'columns' => ['id', 'doctor_id', 'plato_calendar_color_id', 'name', 'is_active'],
                'rules' => (new StorePlatoCalendarRequest)->rules(),
                'delete' => true,
            ],
            'articles' => [
                'model' => CmsArticle::class,
                'columns' => ['id', 'title', 'slug', 'body', 'excerpt', 'category', 'category_id', 'is_featured', 'author_name', 'status', 'published_at'],
                'rules' => Arr::except((new StoreCmsArticleRequest)->rules(), ['featured_image', 'slug']),
            ],
            'article_categories' => [
                'model' => CmsArticleCategory::class,
                'columns' => ['id', 'name', 'slug', 'status'],
                'rules' => ['name' => ['required', 'string', 'max:120'], 'status' => ['in:active,inactive']],
            ],
            'sliders' => [
                'model' => CmsSlider::class,
                'columns' => ['id', 'title', 'link_url', 'button_text', 'image', 'is_active'],
                'rules' => Arr::except((new StoreCmsSliderRequest)->rules(), ['image']),
                'create' => false,
            ],
            'clinic_info' => [
                'model' => CmsClinicInfo::class,
                'columns' => ['id', 'image', 'is_active'],
                'rules' => ['is_active' => ['boolean']],
                'create' => false,
            ],
            'service_packages' => [
                'model' => CmsServicePackage::class,
                'columns' => ['id', 'name', 'description', 'items', 'image', 'gallery', 'whatsapp_number', 'is_active'],
                'rules' => [
                    'name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string'],
                    'items' => ['array', 'list', 'max:50'], 'items.*' => ['required', 'string', 'max:500'],
                    'whatsapp_number' => ['nullable', 'string', 'max:20'], 'is_active' => ['boolean'],
                ],
                'create' => false,
            ],
            'videos' => [
                'model' => CmsVideo::class,
                'columns' => ['id', 'title', 'tiktok_url', 'thumbnail_url', 'tiktok_author', 'status', 'published_at'],
                'rules' => (new StoreCmsVideoRequest)->rules(),
                'delete' => true,
            ],
            'onboarding' => [
                'model' => CmsOnboardingSlide::class,
                'columns' => ['id', 'title', 'subtitle', 'gradient_start', 'gradient_end', 'image', 'video', 'is_active'],
                'rules' => Arr::except((new StoreCmsOnboardingSlideRequest)->rules(), ['image', 'video']),
            ],
            'promotions' => [
                'model' => CmsPromotion::class,
                'columns' => ['id', 'title', 'description', 'promo_code', 'cta_text', 'cta_link', 'valid_from', 'valid_until', 'usage_limit', 'code_unique', 'is_active'],
                'rules' => Arr::except((new StoreCmsPromotionRequest)->rules(), ['image']),
            ],
            'legal_pages' => [
                'model' => CmsLegalPage::class,
                'columns' => ['id', 'slug', 'title', 'last_updated', 'sections', 'is_active'],
                'rules' => [
                    'slug' => ['required', 'string', 'max:50', 'alpha_dash:ascii', 'unique:cms_legal_pages,slug'],
                    'title' => ['required', 'string', 'max:255'], 'last_updated' => ['nullable', 'date'],
                    'sections' => ['array', 'list', 'max:50'],
                    'sections.*' => ['required', 'array:heading,body'],
                    'sections.*.heading' => ['required', 'string', 'max:255'],
                    'sections.*.body' => ['required', 'string', 'max:20000'],
                    'is_active' => ['boolean'],
                ],
                'unique' => 'slug',
                'delete' => true,
            ],
            'loyalty_rewards' => [
                'model' => LoyaltyReward::class,
                'columns' => ['id', 'name', 'description', 'type', 'points_cost', 'service_package_id', 'stock', 'cta_text', 'sort_order', 'is_active'],
                'rules' => array_replace(Arr::except((new StoreLoyaltyRewardRequest)->rules(), ['image']), ['type' => ['required', 'in:discount,service,product']]),
            ],
            'loyalty_redemptions' => [
                'model' => LoyaltyRedemption::class,
                'columns' => ['id', 'patient_id', 'reward_id', 'redemption_code', 'status', 'points', 'expires_at', 'created_at'],
            ],
            'voucher_claims' => [
                'model' => UserVoucher::class,
                'columns' => ['id', 'patient_id', 'promotion_id', 'code', 'used_at', 'expires_at', 'created_at'],
            ],
            'notification_history' => [
                'model' => NotificationLog::class,
                'columns' => ['id', 'title', 'status', 'sent_at', 'created_at'],
            ],
            'mobile_accounts' => [
                'model' => Patient::class,
                'columns' => ['id', 'name', 'idplato', 'referred_by', 'created_at'],
            ],
            'admin_users' => [
                'model' => User::class,
                'columns' => ['id', 'name', 'email', 'role', 'branch_id'],
            ],
        ];
    }

    private function save(array $resource, ?Model $record, array $values): array
    {
        $rules = $resource['rules'] ?? [];
        if ($rules === [] || (! $record && ! ($resource['create'] ?? true))) {
            throw new InvalidArgumentException('This operation is unavailable for the selected resource.');
        }

        $unknown = array_diff(array_keys($values), array_keys($rules));
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unsupported fields: '.implode(', ', $unknown));
        }

        if ($record && isset($resource['unique'])) {
            $field = $resource['unique'];
            $rules[$field] = array_values(array_filter($rules[$field], fn (string $rule) => ! str_starts_with($rule, 'unique:')));
            $rules[$field][] = Rule::unique($record->getTable(), $field)->ignore($record);
        }

        $input = array_replace($record?->only(array_keys($rules)) ?? [], $values);
        $data = Arr::only(Validator::make($input, $rules)->validate(), array_keys($values));

        if ($resource['model'] === CmsArticle::class && array_key_exists('category_id', $data)) {
            $data['category'] = CmsArticleCategory::find($data['category_id'])?->name;
        }

        if (in_array($resource['model'], [CmsArticle::class, CmsVideo::class], true)) {
            if (! $record) {
                $data['status'] ??= 'draft';
            }
            if (($data['status'] ?? null) === 'published' && empty($input['published_at'])) {
                $data['published_at'] = now();
            }
        }

        $record ??= new $resource['model'];
        $record->fill($data)->save();

        return ['record' => $record->refresh()->only($resource['columns'])];
    }

    private function delete(array $resource, Model $record): array
    {
        if (! ($resource['delete'] ?? false)) {
            throw new InvalidArgumentException('Deletion is unavailable for the selected resource.');
        }

        $record->delete();

        return ['deleted' => true, 'id' => $record->getKey()];
    }

    private function tool(string $name, string $description, array $properties, array $required = [], bool $readOnly = true, bool $destructive = false): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => [
                'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => $readOnly, 'destructiveHint' => $destructive],
        ];
    }
}
