<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \App\View\Avatars $avatars */ ?>
<?php $this->extends('layouts/base') ?>
<?php $user = $avatars->user() ?>
<?php /* The listener's shell: the library pages sit in it. The player that
   stays put between pages is P6's; the links are added as their pages land. */ ?>
<nav class="navbar navbar-expand-md app-nav" aria-label="Main">
    <div class="container-xl">
        <a class="navbar-brand app-brand" href="/home">Soprano</a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#app-nav-links" aria-controls="app-nav-links" aria-expanded="false" aria-label="Menu">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="app-nav-links">
            <ul class="navbar-nav me-auto">
                <li class="nav-item"><a class="nav-link" href="/home">Home</a></li>
                <li class="nav-item"><a class="nav-link" href="/search">Search</a></li>
                <li class="nav-item"><a class="nav-link" href="/playlists">Playlists</a></li>
                <li class="nav-item"><a class="nav-link" href="/radio">Radio</a></li>
                <li class="nav-item"><a class="nav-link" href="/podcasts">Podcasts</a></li>
            </ul>
            <?php if ($user !== null): ?>
            <div class="dropdown">
                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="bi bi-person-circle" aria-hidden="true"></i> <?= $this->e($user->username) ?>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" href="/admin/settings">Settings</a></li>
                    <?php if ($user->role === \App\Entities\Role::Admin): ?>
                    <li><a class="dropdown-item" href="/admin">Admin</a></li>
                    <?php endif ?>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <form method="post" action="/logout">
                            <?= $this->csrf() ?>
                            <button class="dropdown-item" type="submit">Sign out</button>
                        </form>
                    </li>
                </ul>
            </div>
            <?php endif ?>
        </div>
    </div>
</nav>
<div class="container-xl app-body">
    <?= $this->section('content') ?>
</div>
