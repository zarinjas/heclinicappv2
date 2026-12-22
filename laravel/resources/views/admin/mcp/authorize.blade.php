<!doctype html>
<html lang="ms">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Benarkan sambungan AI</title></head>
<body style="font-family:system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:0 1rem;color:#0f1b3d">
    <h1>Benarkan sambungan AI?</h1>
    <p><strong>{{ $client->name }}</strong> meminta akses ke tool admin He Clinic sebagai <strong>{{ $user->name }}</strong>.</p>
    <p>Sambungan ini boleh membaca data dan melakukan tindakan yang tersedia, termasuk menghantar notifikasi dan mencipta promosi. Benarkan hanya jika anda sendiri memulakan sambungan ini.</p>
    <form method="POST" action="{{ route('passport.authorizations.approve') }}">
        @csrf
        <input type="hidden" name="auth_token" value="{{ $authToken }}">
        <button type="submit">Benarkan</button>
    </form>
    <form method="POST" action="{{ route('passport.authorizations.deny') }}" style="margin-top:1rem">
        @csrf
        @method('DELETE')
        <input type="hidden" name="auth_token" value="{{ $authToken }}">
        <button type="submit">Tolak</button>
    </form>
</body>
</html>
