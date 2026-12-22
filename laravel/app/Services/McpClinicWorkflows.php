<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\LoyaltyRedemption;
use App\Models\Patient;
use App\Models\PatientMetadata;
use App\Models\User;
use App\Models\UserVoucher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use RuntimeException;

final class McpClinicWorkflows
{
    public function __construct(
        private readonly PlatoProxyService $plato,
        private readonly PatientDocumentService $documents,
        private readonly LoyaltyService $loyalty,
        private readonly VoucherService $vouchers,
        private readonly PatientMergeService $patientMerge,
        private readonly PlatoAccountLinkService $accountLinks,
    ) {}

    public function tools(): array
    {
        $text = ['type' => 'string'];
        $id = ['type' => 'integer', 'minimum' => 1];
        $patient = ['patient_id' => $text];

        return [
            $this->tool('plato_list_patient_records', 'Read one patient’s invoices, payments or letters from Plato. Use the Plato patient ID.', $patient + [
                'kind' => ['type' => 'string', 'enum' => ['invoice', 'payment', 'letter']],
                'page' => $id,
            ], ['patient_id', 'kind']),
            $this->tool('plato_cancel_appointment', 'Cancel a Plato appointment by its Plato ID using the same endpoint as the mobile app. Verify the appointment and confirm the cancellation with the admin.', [
                'appointment_id' => $text, 'reason' => $text,
            ], ['appointment_id', 'reason'], false, true),
            $this->tool('list_patient_documents', 'List documents that the mobile app can retrieve for a patient. Use the Plato patient ID.', $patient, ['patient_id']),
            $this->tool('delete_patient_document', 'Delete one uploaded patient document using its numeric ID from list_patient_documents. Confirm the patient and document first.', [
                'id' => $id,
            ], ['id'], false, true),
            $this->tool('save_patient_metadata', 'Update admin patient notes, tags, or status. Use the Plato patient ID. Fields omitted from the request are preserved.', $patient + [
                'notes' => ['type' => ['string', 'null']],
                'tags' => ['type' => ['array', 'null'], 'items' => $text],
                'status' => ['type' => ['string', 'null'], 'enum' => ['normal', 'vip', 'blocked', null]],
            ], ['patient_id'], false),
            $this->tool('process_counter_redemption', 'Fulfill or cancel a voucher or loyalty redemption using the counter workflow. Use the numeric record ID from list_clinic_records.', [
                'id' => $id, 'type' => ['type' => 'string', 'enum' => ['voucher', 'loyalty']],
                'action' => ['type' => 'string', 'enum' => ['fulfill', 'cancel']],
            ], ['id', 'type', 'action'], false, true),
            $this->tool('merge_mobile_accounts', 'Merge a duplicate mobile account into the primary mobile account using the admin merge workflow. Verify that both accounts belong to the same person and ask the admin to confirm both IDs.', [
                'primary_id' => $id, 'duplicate_id' => $id,
            ], ['primary_id', 'duplicate_id'], false, true),
            $this->tool('relink_mobile_account', 'Relink a mobile account to a matching Plato record. Plato must confirm the record matches the account phone or NRIC.', [
                'account_id' => $id, 'plato_id' => $text,
            ], ['account_id', 'plato_id'], false),
            $this->tool('plato_merge_patient_records', 'Irreversibly merge two verified Plato records for one mobile account. The existing Plato merge setting must be enabled. Ask the admin to provide the exact acknowledgement phrase displayed in the account page.', [
                'account_id' => $id, 'survivor_id' => $text, 'merged_id' => $text, 'acknowledge' => $text,
            ], ['account_id', 'survivor_id', 'merged_id', 'acknowledge'], false, true),
        ];
    }

    public function call(string $name, array $args, ?User $actor): ?array
    {
        return match ($name) {
            'plato_list_patient_records' => $this->listPlatoPatientRecords($args),
            'plato_cancel_appointment' => $this->cancelPlatoAppointment($args),
            'list_patient_documents' => [
                'documents' => $this->documents->list($this->validate($args, ['patient_id' => $this->idRules()])['patient_id']),
            ],
            'delete_patient_document' => $this->deletePatientDocument($args),
            'save_patient_metadata' => $this->savePatientMetadata($args, $this->requireActor($actor)),
            'process_counter_redemption' => $this->processRedemption($args, $this->requireActor($actor)),
            'merge_mobile_accounts' => $this->mergeAccounts($args, $this->requireActor($actor)),
            'relink_mobile_account' => $this->relinkAccount($args, $this->requireActor($actor)),
            'plato_merge_patient_records' => $this->mergePlatoRecords($args, $this->requireActor($actor)),
            default => null,
        };
    }

    private function listPlatoPatientRecords(array $args): array
    {
        $data = $this->validate($args, [
            'patient_id' => $this->idRules(),
            'kind' => ['required', 'in:invoice,payment,letter'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $result = $this->plato->proxy('GET', $data['kind'], [
            'patient_id' => $data['patient_id'],
            'current_page' => $data['page'] ?? 1,
        ]);
        $this->requirePlatoSuccess($result);

        return ['records' => $result['data'] ?? [], 'stale' => isset($result['headers']['x-plato-data-stale'])];
    }

    private function cancelPlatoAppointment(array $args): array
    {
        $data = $this->validate($args, [
            'appointment_id' => $this->idRules(),
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $id = $data['appointment_id'];
        $local = Appointment::where('plato_appointment_id', $id)->first();
        if ($local?->status === 'cancelled') {
            return ['appointment_id' => $id, 'status' => 'cancelled'];
        }

        $result = $this->plato->proxy('POST', "appointment/{$id}/cancel", [], ['reason' => $data['reason']]);
        $this->requirePlatoSuccess($result);

        $local?->update(['status' => 'cancelled']);
        if ($local?->patient_plato_id) {
            $this->plato->invalidatePatient($local->patient_plato_id);
        }
        $this->plato->invalidate('appointment', ['id' => $id]);

        return ['appointment_id' => $id, 'status' => 'cancelled'];
    }

    private function deletePatientDocument(array $args): array
    {
        $data = $this->validate($args, ['id' => ['required', 'integer', 'min:1']]);
        if (! $this->documents->deleteById($data['id'])) {
            throw new InvalidArgumentException('Patient document was not found.');
        }

        return ['deleted' => true, 'id' => $data['id']];
    }

    private function savePatientMetadata(array $args, User $actor): array
    {
        $data = $this->validate($args, [
            'patient_id' => $this->idRules(),
            'notes' => ['nullable', 'string', 'max:5000'],
            'tags' => ['nullable', 'array', 'list', 'max:25'],
            'tags.*' => ['required', 'string', 'max:100'],
            'status' => ['nullable', 'in:normal,vip,blocked'],
        ]);
        $id = $data['patient_id'];
        unset($data['patient_id']);
        if ($data === []) {
            throw new InvalidArgumentException('Provide notes, tags, or status to update.');
        }

        PatientMetadata::updateOrCreate(['patient_plato_uid' => $id], $data + ['updated_by' => $actor->id]);

        return ['patient_id' => $id, 'updated' => array_keys($data)];
    }

    private function processRedemption(array $args, User $actor): array
    {
        $data = $this->validate($args, [
            'id' => ['required', 'integer', 'min:1'],
            'type' => ['required', 'in:voucher,loyalty'],
            'action' => ['required', 'in:fulfill,cancel'],
        ]);

        return DB::transaction(function () use ($data, $actor) {
            $fulfill = $data['action'] === 'fulfill';
            if ($data['type'] === 'voucher') {
                $record = UserVoucher::lockForUpdate()->findOrFail($data['id']);
                $result = $fulfill ? $this->vouchers->fulfill($record, $actor) : $this->vouchers->cancel($record);
            } else {
                $record = LoyaltyRedemption::lockForUpdate()->findOrFail($data['id']);
                $result = $fulfill ? $this->loyalty->fulfillRedemption($record, $actor) : $this->loyalty->cancelRedemption($record, $actor);
            }

            if (! ($result['status'] ?? false)) {
                throw new InvalidArgumentException($result['message'] ?? 'The redemption could not be processed.');
            }

            return $result;
        });
    }

    private function mergeAccounts(array $args, User $actor): array
    {
        $data = $this->validate($args, [
            'primary_id' => ['required', 'integer', 'min:1'],
            'duplicate_id' => ['required', 'integer', 'min:1', 'different:primary_id'],
        ]);
        $primary = Patient::findOrFail($data['primary_id']);
        $duplicate = Patient::findOrFail($data['duplicate_id']);
        $this->patientMerge->merge($primary, $duplicate, $actor);

        return ['merged' => true, 'primary_id' => $primary->id, 'duplicate_id' => $duplicate->id];
    }

    private function requireActor(?User $actor): User
    {
        return $actor ?? throw new InvalidArgumentException('This operation requires a linked super admin. Reconnect with OAuth or regenerate the shared Claude token from the admin panel.');
    }

    private function relinkAccount(array $args, User $actor): array
    {
        $data = $this->validate($args, [
            'account_id' => ['required', 'integer', 'min:1'],
            'plato_id' => $this->idRules(),
        ]);
        $account = Patient::findOrFail($data['account_id']);
        $this->accountLinks->relink($account, $data['plato_id'], $actor);

        return ['account_id' => $account->id, 'plato_id' => $account->idplato];
    }

    private function mergePlatoRecords(array $args, User $actor): array
    {
        $data = $this->validate($args, [
            'account_id' => ['required', 'integer', 'min:1'],
            'survivor_id' => $this->idRules(),
            'merged_id' => $this->idRules(),
            'acknowledge' => ['required', 'string', 'max:500'],
        ]);
        $account = Patient::findOrFail($data['account_id']);
        $this->accountLinks->merge($account, $data['survivor_id'], $data['merged_id'], $data['acknowledge'], $actor);

        return ['account_id' => $account->id, 'plato_id' => $account->idplato, 'merged' => true];
    }

    private function requirePlatoSuccess(array $result): void
    {
        $status = $result['status'] ?? 500;
        if (! empty($result['error']) || $status < 200 || $status >= 300) {
            throw new RuntimeException('Plato rejected the request (HTTP '.$status.').');
        }
    }

    private function idRules(): array
    {
        return ['required', 'string', 'max:191', 'regex:/^[A-Za-z0-9_-]+$/D'];
    }

    private function validate(array $args, array $rules): array
    {
        return Validator::make($args, $rules)->validate();
    }

    private function tool(string $name, string $description, array $properties, array $required, bool $readOnly = true, bool $destructive = false): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => $readOnly, 'destructiveHint' => $destructive],
        ];
    }
}
