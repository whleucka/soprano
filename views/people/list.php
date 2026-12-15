<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\Entities\User $user whose followers, or whom they follow */ ?>
<?php /** @var string $heading */ ?>
<?php /** @var list<array{username: string, avatar: ?string, followed: bool, me: bool}> $people */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $this->e($heading) ?> · <?= $this->e($user->username) ?> · Soprano<?php $this->stop() ?>
<?php $back = '/user/' . $user->username . '/' . strtolower($heading) ?>

<p class="lib-kind"><a href="/user/<?= $this->e($user->username) ?>"><?= $this->e($user->username) ?></a></p>
<h1 class="lib-title"><?= $this->e($heading) ?></h1>

<?php if ($people === []): ?>
<p class="lib-empty lib-section"><?= $heading === 'Followers' ? 'Nobody follows ' . $this->e($user->username) . ' yet.' : $this->e($user->username) . ' does not follow anyone yet.' ?></p>
<?php else: ?>
<section class="lib-section">
    <?= $this->partial('people/cards', ['people' => $people, 'back' => $back]) ?>
</section>
<?php endif ?>
