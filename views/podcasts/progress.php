<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array<string, mixed>> $episodes from Podcasts::inProgress() */ ?>
<?php /** @var string $back the page to come back to after a dismiss */ ?>
<?php /* Episodes part-heard, as one row of cards like home's others (P6e): the
   cover resumes it, with how far along on its foot and a cross in its corner
   to put it aside; the title has two lines to say itself. */ ?>
<ul class="lib-row">
    <?php foreach ($episodes as $episode): ?>
    <li>
        <button class="pod-resume lib-playable" type="button" data-play="/player/play/episode/<?= $this->e($episode['episode_id']) ?>" data-track="<?= $this->e($episode['episode_id']) ?>" title="Resume">
            <span class="pod-resume-art">
            <?= $this->partial('partials/library/cover', ['src' => $episode['art'], 'alt' => '', 'size' => 'sm', 'icon' => 'bi-mic']) ?>
            <i class="bi bi-play-circle-fill lib-play-mark is-top" aria-hidden="true"></i>
            <i class="bi bi-volume-up-fill lib-now-mark" aria-hidden="true"></i>
            <?php if ($episode['progress'] !== null): ?>
            <progress class="pod-resume-bar" max="100" value="<?= $episode['progress']['percent'] ?>"><?= $episode['progress']['percent'] ?>%</progress>
            <?php endif ?>
            </span>
            <span class="pod-resume-title"><span class="visually-hidden">Resume </span><?= $this->e($episode['episode_title']) ?></span>
        </button>
        <a class="lib-card-meta" href="/podcasts/<?= $this->e($episode['podcast_hash']) ?>"><?= $this->e($episode['podcast_title']) ?></a>
        <?php if ($episode['progress'] !== null): ?>
        <span class="lib-card-meta"><?= $episode['progress']['left_min'] ?> min left</span>
        <?php endif ?>
        <form class="pod-dismiss" method="post" action="/podcasts/progress/<?= $this->e($episode['episode_id']) ?>/dismiss">
            <?= $this->csrf() ?>
            <input type="hidden" name="back" value="<?= $this->e($back) ?>">
            <button type="submit" title="Remove from Continue listening"><i class="bi bi-x-lg" aria-hidden="true"></i><span class="visually-hidden">Remove <?= $this->e($episode['episode_title']) ?> from Continue listening</span></button>
        </form>
    </li>
    <?php endforeach ?>
</ul>
