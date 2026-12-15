<?php /** @var \Hydra\View\Template $this */ ?>
<?php /** @var array{shuffle: bool, repeat: string, crossfade: bool, data_saver: bool, transcode: bool, share_listening: bool} $settings */ ?>
<?= $this->partial('admin/settings/nav', ['current' => 'player']) ?>

<form id="player-form"
      method="post"
      action="/admin/settings/player"
      hx-nonce="<?= $this->e($this->cspNonce()) ?>"
      hx-post="/admin/settings/player"
      hx-target="#admin-frame">
    <?= $this->csrf() ?>

    <fieldset class="mb-4">
        <legend class="form-label">A new queue starts with</legend>
        <div class="form-check form-switch">
            <input type="hidden" name="shuffle" value="0">
            <input class="form-check-input" type="checkbox" role="switch" id="player-shuffle" name="shuffle" value="1"<?= $settings['shuffle'] ? ' checked' : '' ?>>
            <label class="form-check-label" for="player-shuffle">Shuffle on</label>
        </div>
        <label class="form-label mt-3" for="player-repeat">Repeat</label>
        <select class="form-select" id="player-repeat" name="repeat">
            <?php foreach (['off' => 'Off', 'all' => 'The whole queue', 'one' => 'One track'] as $mode => $label): ?>
            <option value="<?= $mode ?>"<?= $settings['repeat'] === $mode ? ' selected' : '' ?>><?= $label ?></option>
            <?php endforeach ?>
        </select>
        <p class="form-text">Saving also sets shuffle and repeat on what is playing in this browser now.</p>
    </fieldset>

    <fieldset class="mb-4">
        <legend class="form-label">Playback</legend>
        <div class="form-check form-switch">
            <input type="hidden" name="crossfade" value="0">
            <input class="form-check-input" type="checkbox" role="switch" id="player-crossfade" name="crossfade" value="1"<?= $settings['crossfade'] ? ' checked' : '' ?>>
            <label class="form-check-label" for="player-crossfade">Crossfade between tracks</label>
        </div>
        <div class="form-check form-switch">
            <input type="hidden" name="transcode" value="0">
            <input class="form-check-input" type="checkbox" role="switch" id="player-transcode" name="transcode" value="1"<?= $settings['transcode'] ? ' checked' : '' ?>>
            <label class="form-check-label" for="player-transcode">Send lossless tracks as Opus</label>
        </div>
        <p class="form-text">Lossless files are large; Opus at the server's bitrate sounds the same to most ears and starts far sooner on a slow connection. Off sends every file as it is.</p>
        <div class="form-check form-switch">
            <input type="hidden" name="data_saver" value="0">
            <input class="form-check-input" type="checkbox" role="switch" id="player-data-saver" name="data_saver" value="1"<?= $settings['data_saver'] ? ' checked' : '' ?>>
            <label class="form-check-label" for="player-data-saver">Data saver</label>
        </div>
        <p class="form-text">Shrinks big MP3s and other lossy files to Opus too, for mobile data.</p>
    </fieldset>

    <fieldset class="mb-4">
        <legend class="form-label">Profile</legend>
        <div class="form-check form-switch">
            <input type="hidden" name="share_listening" value="0">
            <input class="form-check-input" type="checkbox" role="switch" id="player-share-listening" name="share_listening" value="1"<?= $settings['share_listening'] ? ' checked' : '' ?>>
            <label class="form-check-label" for="player-share-listening">Show my listening on my profile</label>
        </div>
        <p class="form-text">What you played lately, your top artists and albums, and your totals, for anyone signed in here; and your plays in other people's &ldquo;Others played&rdquo;. Off, your profile shows only your name, who you follow, and the playlists you chose to show.</p>
    </fieldset>

    <div class="admin-form-actions">
        <button class="btn btn-primary" type="submit">Save</button>
    </div>
</form>
