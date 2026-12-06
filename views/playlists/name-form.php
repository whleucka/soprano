<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $action */ ?>
<?php /** @var string $button */ ?>
<?php /** @var string $name */ ?>
<?php /** @var string|null $error */ ?>
<?php /** @var array<string, string> $hidden more fields to send */ ?>
<?php $hidden ??= [] ?>
<?php $id = 'name-' . substr(md5($action), 0, 8) ?>
<form class="pl-name-form" method="post" action="<?= $this->e($action) ?>">
    <?= $this->csrf() ?>
    <?php foreach ($hidden as $field => $value): ?>
    <input type="hidden" name="<?= $this->e($field) ?>" value="<?= $this->e($value) ?>">
    <?php endforeach ?>
    <label class="visually-hidden" for="<?= $this->e($id) ?>">Playlist name</label>
    <div class="input-group">
        <input class="form-control<?= $error !== null ? ' is-invalid' : '' ?>" type="text" id="<?= $this->e($id) ?>" name="title" value="<?= $this->e($name) ?>" maxlength="<?= \App\Controllers\PlaylistController::MAX_NAME ?>" placeholder="Playlist name" required<?= $error !== null ? ' aria-describedby="' . $this->e($id) . '-error"' : '' ?>>
        <button class="btn btn-primary" type="submit"><?= $this->e($button) ?></button>
    </div>
    <?php if ($error !== null): ?>
    <div class="invalid-feedback d-block" id="<?= $this->e($id) ?>-error"><?= $this->e($error) ?></div>
    <?php endif ?>
</form>
