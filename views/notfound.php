<?php
/** @var string|null $errorTitle */
/** @var string|null $errorMessage */
?>
<h1><?= e($errorTitle ?? 'Not found') ?></h1>
<p><?= e($errorMessage ?? 'That page does not exist.') ?></p>
<p><a class="btn" href="/">Back to sites</a></p>
