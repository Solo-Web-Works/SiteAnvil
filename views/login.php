<?php /** @var string $error */ ?>
<section class="login">
    <h1>Sign in</h1>

    <?php if (!$hasUsers): ?>
    <p class="flash flash-error">There is no admin user yet.</p>
    <p>Create one on the server:</p>
    <pre class="mono">sudo /srv/siteanvil/bin/siteanvil user:create admin</pre>
    <?php else: ?>
        <?php if ($error !== ''): ?>
        <p class="flash flash-error"><?= e($error) ?></p>
        <?php endif; ?>

        <form method="post" action="/login" class="card form">
            <input type="hidden" name="_token" value="<?= e($csrf) ?>">
            <label>User name
                <input type="text" name="username" autocomplete="username" required autofocus>
            </label>
            <label>Password
                <input type="password" name="password" autocomplete="current-password" required>
            </label>
            <button type="submit" class="btn">Sign in</button>
        </form>
    <?php endif; ?>
</section>
