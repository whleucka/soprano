<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $id the heading's id, which its section is labelled by */ ?>
<?php /** @var string $title */ ?>
<?php /** @var string $icon a Bootstrap icon */ ?>
<?php /** @var string|null $more where the whole of it is */ ?>
<?php $more ??= null ?>
<div class="lib-row-head">
    <h2 class="lib-h2" id="<?= $this->e($id) ?>"><i class="bi <?= $this->e($icon) ?>" aria-hidden="true"></i> <?= $this->e($title) ?></h2>
    <?php if ($more !== null): ?>
    <a class="lib-more" href="<?= $this->e($more) ?>">More<span class="visually-hidden"> <?= $this->e($title) ?></span></a>
    <?php endif ?>
</div>
