<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array<string, mixed>> $episodes from Podcasts::inProgress() */ ?>
<?php /** @var string $back the page to come back to after a dismiss */ ?>
<ul class="pod-progress">
    <?php foreach ($episodes as $episode): ?>
    <li>
        <button class="btn btn-sm btn-outline-secondary pod-play" type="button" data-play="/player/play/episode/<?= $this->e($episode['episode_id']) ?>" data-track="<?= $this->e($episode['episode_id']) ?>" title="Resume"><i class="bi bi-play-fill" aria-hidden="true"></i><span class="visually-hidden">Resume <?= $this->e($episode['episode_title']) ?></span></button>
        <?= $this->partial('partials/library/cover', ['src' => $episode['art'], 'alt' => '', 'size' => 'xs', 'icon' => 'bi-mic']) ?>
        <span class="pod-progress-text">
            <span><?= $this->e($episode['episode_title']) ?></span>
            <a class="lib-card-meta" href="/podcasts/<?= $this->e($episode['podcast_hash']) ?>"><?= $this->e($episode['podcast_title']) ?></a>
            <?php if ($episode['progress'] !== null): ?>
            <span class="lib-card-meta"><?= $episode['progress']['left_min'] ?> min left</span>
            <progress class="pod-bar" max="100" value="<?= $episode['progress']['percent'] ?>"><?= $episode['progress']['percent'] ?>%</progress>
            <?php endif ?>
        </span>
        <form method="post" action="/podcasts/progress/<?= $this->e($episode['episode_id']) ?>/dismiss">
            <?= $this->csrf() ?>
            <input type="hidden" name="back" value="<?= $this->e($back) ?>">
            <button class="btn btn-sm btn-outline-secondary" type="submit" title="Remove from Continue listening"><i class="bi bi-x-lg" aria-hidden="true"></i><span class="visually-hidden">Remove <?= $this->e($episode['episode_title']) ?> from Continue listening</span></button>
        </form>
    </li>
    <?php endforeach ?>
</ul>
