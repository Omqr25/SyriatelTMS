
<!DOCTYPE html>
<html lang="en">
<head>
    <meta name="referrer" content="no-referrer">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password - Syriatel TMS</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            margin: 0;
        }

        .card {
            background: white;
            padding: 30px;
            border-radius: 12px;
            width: 100%;
            max-width: 400px;
            box-shadow: 0 4px 15px #0001;
        }

        h2 { text-align: center; }
        label { display: block; margin-top: 16px; }
        input {
            box-sizing: border-box;
            width: 100%;
            padding: 11px;
            margin-top: 6px;
            border: 1px solid #ccc;
            border-radius: 6px;
        }

        button {
            width: 100%;
            margin-top: 22px;
            padding: 12px;
            border: 0;
            border-radius: 6px;
            background: #1268a8;
            color: white;
            cursor: pointer;
        }

        #message { margin-top: 16px; }
    </style>
</head>
<body>
<div class="card">
    <h2>{{ request()->boolean('activate') ? 'Activate Your Account' : 'Reset Your Password' }}</h2>

    <form id="resetForm">
        <label for="email">Email</label>
        <input
            type="email"
            id="email"
            name="email"
            required
        >

        <p>Use at least {{ config('auth.accounts.password_min') }} characters with uppercase and lowercase letters, a number and a symbol. Maximum 72 bytes.</p>
        <label for="password">New Password</label>
        <input
            type="password"
            id="password"
            name="password"
            minlength="{{ config('auth.accounts.password_min') }}"
            required
        >

        <label for="password_confirmation">Confirm Password</label>
        <input
            type="password"
            id="password_confirmation"
            name="password_confirmation"
            minlength="{{ config('auth.accounts.password_min') }}"
            required
        >

        <button type="submit">{{ request()->boolean('activate') ? 'Activate Account' : 'Reset Password' }}</button>
        <p id="message" role="status"></p>
    </form>
</div>

<script>
    const params = new URLSearchParams(window.location.search);

    document.getElementById('email').value =
        params.get('email') || '';

    const token = params.get('token');

    document.getElementById('resetForm').addEventListener(
        'submit',
        async function (event) {
            event.preventDefault();

            const message = document.getElementById('message');
            const password = document.getElementById('password').value;
            const confirmation =
                document.getElementById('password_confirmation').value;

            if (!token) {
                message.textContent = 'Reset token is missing from the link.';
                return;
            }

            if (password !== confirmation) {
                message.textContent = 'Passwords do not match.';
                return;
            }

            message.textContent = 'Resetting password...';

            try {
                const nonce = crypto.getRandomValues(new Uint8Array(16));
                const response = await fetch(
                    '/api/v1/auth/reset-password',
                    {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-Request-Timestamp': String(Math.floor(Date.now() / 1000)),
                            'X-Request-Nonce': Array.from(nonce, byte => byte.toString(16).padStart(2, '0')).join('')
                        },
                        body: JSON.stringify({
                            email: document.getElementById('email').value,
                            token: token,
                            password: password,
                            password_confirmation: confirmation
                        })
                    }
                );

                const result = await response.json();

                if (response.ok) {
                    message.textContent =
                        result.message || 'Password reset successfully.';
                    document.getElementById('resetForm').reset();
                } else {
                    message.textContent =
                        result.message || 'Unable to reset password.';
                }
            } catch (error) {
                message.textContent =
                    'Could not connect to the server. Please try again.';
            }
        }
    );
</script>
</body>
</html>
