<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $action where the POST goes */ ?>
<?php /** @var bool $liked */ ?>
<?php /** @var string $label what is liked, for a screen reader: "Like Album A" */ ?>
<?php /** @var string $back the page to come back to */ ?>
<?php /** @var bool $plain a bare heart, as on a track row, rather than a button */ ?>
<?php $plain ??= false ?>
<?php /** @var string|null $track a track's hash: the player likes it in place, and keeps every heart for it in step */ ?>
<?php $track ??= null ?>
<?php /* Two ways a heart answers, on purpose. Most post through the boost and
   the page is drawn again, because more than the heart changed: an album's
   or an artist's heart likes every row on the page, and a station or a show
   moves into Liked. A track's heart changes only hearts, the player bar's
   among them, so player.js answers it in place and keeps them all in step,
   and a long list keeps its place. */ ?>
<form class="lib-heart" method="post" action="<?= $this->e($action) ?>"<?php if ($track !== null): ?> data-like-track="<?= $this->e($track) ?>"<?php endif ?>>
    <?= $this->csrf() ?>
    <input type="hidden" name="back" value="<?= $this->e($back) ?>">
    <button type="submit" class="<?= $plain ? 'lib-heart-plain' : 'btn btn-sm ' . ($liked ? 'btn-primary' : 'btn-outline-secondary') ?>" aria-pressed="<?= $liked ? 'true' : 'false' ?>" title="<?= $liked ? 'Unlike' : 'Like' ?>">
        <i class="bi <?= $liked ? 'bi-heart-fill' : 'bi-heart' ?>" aria-hidden="true"></i>
        <span class="visually-hidden"><?= $this->e(($liked ? 'Unlike ' : 'Like ') . $label) ?></span>
    </button>
</form>
