<?php
/** @var list<string> $errors */
/** @var array<string, string> $values */
/** @var string $suffix */
?>
<h1>New site</h1>

<?php if ($errors !== []): ?>
<ul class="errors">
    <?php foreach ($errors as $error): ?>
    <li><?= e($error) ?></li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>

<form method="post" action="/sites" class="card form">
    <input type="hidden" name="_token" value="<?= e($csrf) ?>">

    <label>Site name
        <input type="text" name="slug" value="<?= e($values['slug']) ?>" placeholder="blog" maxlength="32" required autofocus>
        <span class="hint">2 to 32 characters: a-z, 0-9 and "-". The URL becomes http://blog.<?= e($suffix) ?>.</span>
    </label>

    <label>WordPress admin user
        <input type="text" name="admin_user" value="<?= e($values['admin_user']) ?>" maxlength="60" required>
    </label>

    <label>Admin email <span class="optional">(optional)</span>
        <input type="email" name="admin_email" value="<?= e($values['admin_email']) ?>" placeholder="me@example.com" maxlength="190">
    </label>

    <label>PHP version
        <input type="text" name="php_version" value="<?= e($values['php_version']) ?>" maxlength="8" required>
        <span class="hint">This server has PHP 8.5 only.</span>
    </label>

    <label>Plugins <span class="optional">(optional)</span>
        <textarea name="plugins" rows="3" maxlength="2000" placeholder="classic-editor"><?= e($values['plugins']) ?></textarea>
        <span class="hint">One wordpress.org plugin slug per line, or split by commas. A bad slug is only a warning.</span>
    </label>

    <div class="actions">
        <button type="submit" class="btn">Create site</button>
        <a class="btn btn-quiet" href="/">Cancel</a>
    </div>
</form>

<p class="muted">The worker creates the site in the background. You will see the job log.</p>
