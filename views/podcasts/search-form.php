<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $query */ ?>
<?php /* The library's search form (search/form.php), over podcasts. */ ?>
<form class="search-form" method="get" action="/podcasts/search" role="search">
    <label class="visually-hidden" for="podcast-q">Search podcasts</label>
    <div class="input-group">
        <input class="form-control" type="search" id="podcast-q" name="q" value="<?= $this->e($query) ?>" placeholder="Podcasts by name or subject" maxlength="<?= \App\Controllers\PodcastController::MAX_QUERY ?>" autocomplete="off" required>
        <button class="btn btn-primary" type="submit"><i class="bi bi-search" aria-hidden="true"></i><span class="visually-hidden">Search</span></button>
    </div>
</form>
