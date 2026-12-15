<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array{username: string, avatar: ?string, followed: bool, me: bool}> $people (App\View\People::cards) */ ?>
<?php /** @var string $back the page a follow comes back to */ ?>
<ul class="ppl-list">
    <?php foreach ($people as $person): ?>
    <li class="ppl-item">
        <a class="ppl-card" href="/user/<?= $this->e($person['username']) ?>">
            <span class="ppl-avatar"><?= $this->partial('partials/library/cover', ['src' => $person['avatar'], 'key' => null, 'alt' => '', 'size' => 'xs', 'icon' => 'bi-person']) ?></span>
            <span class="ppl-name"><?= $this->e($person['username']) ?><?php if ($person['me']): ?> <span class="ppl-you">(you)</span><?php endif ?></span>
        </a>
        <?php if (!$person['me']): ?>
        <?= $this->partial('people/follow', ['username' => $person['username'], 'followed' => $person['followed'], 'back' => $back]) ?>
        <?php endif ?>
    </li>
    <?php endforeach ?>
</ul>
