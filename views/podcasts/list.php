<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $heading */ ?>
<?php /** @var string $query the search, or '' for best of */ ?>
<?php /** @var list<array<string, mixed>> $shows */ ?>
<?php /** @var string|null $more the next page */ ?>
<?php /** @var string $empty */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($heading) ?> · Soprano<?php $this->stop() ?>

<p class="lib-kind"><a href="/podcasts">Podcasts</a></p>
<h1 class="lib-title"><?= $this->e($heading) ?></h1>
<?= $this->partial('podcasts/search-form', ['query' => $query]) ?>
<div class="lib-section">
<?php if ($shows === []): ?>
<p class="lib-empty"><?= $this->e($empty) ?></p>
<?php else: ?>
<?= $this->partial('podcasts/shows', ['shows' => $shows]) ?>
<?php endif ?>
<?php if ($more !== null): ?>
<p class="lib-section"><a class="btn btn-outline-secondary" href="<?= $this->e($more) ?>">More</a></p>
<?php endif ?>
</div>
