<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $q */ ?>
<form class="pl-name-form" method="get" action="/podcasts/search" role="search">
    <label class="visually-hidden" for="podcast-q">Search podcasts</label>
    <div class="input-group">
        <input class="form-control" type="search" id="podcast-q" name="q" value="<?= $this->e($q) ?>" maxlength="<?= \App\Controllers\PodcastController::MAX_QUERY ?>" placeholder="Search podcasts" required>
        <button class="btn btn-primary" type="submit">Search</button>
    </div>
</form>
