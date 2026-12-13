<h2>Welcome to Syriatel Training Management System</h2>
<p>Hello {{ $name }},</p>
<p><a href="{{ $activationUrl }}">Activate your account and choose your password</a></p>
<p>This link can be used once and expires in {{ config('auth.passwords.users.expire') }} minutes.
If it expires, select Forgot your password on the login page to request a new link.</p>
<p>If you did not expect this account, you can ignore this email.</p>
