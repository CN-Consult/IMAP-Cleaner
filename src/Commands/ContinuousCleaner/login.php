<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · Inbox Cleaner</title>
    <link rel="stylesheet" href="/adminlte/css/adminlte.min.css">
    <link rel="stylesheet" href="/adminlte/plugins/fontawesome-free/css/all.min.css">
</head>
<body class="login-page">
    <main class="login-box">
        <h1 class="login-logo"><i class="fas fa-envelope-open-text text-primary mr-2"></i><b>Inbox</b> Cleaner</h1>
        <form method="post" class="card card-body p-4">
            <label for="password">Dashboard password</label>
            <input id="password" class="form-control mb-3" type="password" name="password" autocomplete="current-password" required autofocus>
            <?php if ($_SERVER['REQUEST_METHOD'] === 'POST') : ?>
                <p role="alert" class="text-danger">Incorrect password. Try again.</p>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary">Sign in</button>
        </form>
    </main>
</body>
</html>
