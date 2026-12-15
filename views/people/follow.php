<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $username whom the button follows */ ?>
<?php /** @var bool $followed whether the one looking follows them now */ ?>
<?php /** @var string $back the page to come back to */ ?>
<?php /* A follow posts through the boost and the page is drawn again, as
   most hearts do: the counts beside it change too. */ ?>
<form class="ppl-follow" method="post" action="/user/<?= $this->e($username) ?>/follow">
    <?= $this->csrf() ?>
    <input type="hidden" name="follow" value="<?= $followed ? '0' : '1' ?>">
    <input type="hidden" name="back" value="<?= $this->e($back) ?>">
    <button type="submit" class="btn btn-sm <?= $followed ? 'btn-outline-secondary' : 'btn-primary' ?>" aria-pressed="<?= $followed ? 'true' : 'false' ?>">
        <?php if ($followed): ?>
        <i class="bi bi-person-check" aria-hidden="true"></i> Following<span class="visually-hidden"> <?= $this->e($username) ?>; press to unfollow</span>
        <?php else: ?>
        <i class="bi bi-person-plus" aria-hidden="true"></i> Follow<span class="visually-hidden"> <?= $this->e($username) ?></span>
        <?php endif ?>
    </button>
</form>
