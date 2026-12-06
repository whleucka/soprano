<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $query */ ?>
<form class="search-form" method="get" action="/search" role="search">
    <label class="visually-hidden" for="search-q">Search the library</label>
    <div class="input-group">
        <input class="form-control" type="search" id="search-q" name="q" value="<?= $this->e($query) ?>" placeholder="Artists, albums, tracks" maxlength="<?= \App\Controllers\SearchController::MAX_QUERY ?>" autocomplete="off">
        <button class="btn btn-primary" type="submit"><i class="bi bi-search" aria-hidden="true"></i><span class="visually-hidden">Search</span></button>
    </div>
</form>
