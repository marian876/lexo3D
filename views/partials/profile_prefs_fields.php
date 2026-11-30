<?php
declare(strict_types=1);

use App\Services\AuthService;
use App\Support\Response;

/**
 * Partial reutilizable para elegir visibilidad (perfil y ranking por separado) y avatar liviano.
 * Variables esperadas opcionales:
 * - $prefsUser: array<string, mixed>|null
 * - $prefsIdPrefix: string
 */
$u = $prefsUser ?? null;
$idPrefix = $prefsIdPrefix ?? 'prefs';
$isProfilePublic = $u ? ((int) ($u['profile_public'] ?? 1) === 1) : true;
$isRankingPublic = $u ? ((int) ($u['show_in_ranking'] ?? 1) === 1) : true;
$currentAvatar = (string) ($u['avatar_url'] ?? '');
$hasExternalPhoto = $currentAvatar !== '' && !AuthService::isPresetAvatar($currentAvatar);
$selectedAvatar = $hasExternalPhoto
    ? 'keep'
    : (AuthService::isPresetAvatar($currentAvatar) ? $currentAvatar : 'initial');
$initialChar = $u && !empty($u['display_name'])
    ? mb_strtoupper(mb_substr((string) $u['display_name'], 0, 1, 'UTF-8'), 'UTF-8')
    : '★';
$avatarColor = (string) ($u['avatar_color'] ?? '#6D28D9');
?>
<div class="lx-field" style="gap:8px;">
  <span class="lx-label">Privacidad</span>

  <label class="lx-switch-row" for="<?= Response::e($idPrefix) ?>-profile-public">
    <span class="lx-switch-text">
      <strong>👤 Perfil</strong>
      <small>Activado: público para invitaciones · Desactivado: privado</small>
    </span>
    <span class="lx-switch-control">
      <input type="hidden" name="profile_public" value="0">
      <input
        id="<?= Response::e($idPrefix) ?>-profile-public"
        type="checkbox"
        class="lx-switch-input"
        name="profile_public"
        value="1"
        <?= $isProfilePublic ? 'checked' : '' ?>
      >
      <span class="lx-switch-pill" aria-hidden="true">
        <span class="lx-switch-on">Público</span>
        <span class="lx-switch-off">Privado</span>
      </span>
    </span>
  </label>

  <label class="lx-switch-row" for="<?= Response::e($idPrefix) ?>-ranking-public">
    <span class="lx-switch-text">
      <strong>🏆 Ranking</strong>
      <small>Activado: aparecés en el Ranking · Desactivado: privado</small>
    </span>
    <span class="lx-switch-control">
      <input type="hidden" name="show_in_ranking" value="0">
      <input
        id="<?= Response::e($idPrefix) ?>-ranking-public"
        type="checkbox"
        class="lx-switch-input"
        name="show_in_ranking"
        value="1"
        <?= $isRankingPublic ? 'checked' : '' ?>
      >
      <span class="lx-switch-pill" aria-hidden="true">
        <span class="lx-switch-on">Público</span>
        <span class="lx-switch-off">Privado</span>
      </span>
    </span>
  </label>
</div>

<div class="lx-field">
  <span class="lx-label">Elegí tu avatar <span class="lx-hint" style="font-weight:600;">(liviano, sin fotos pesadas)</span></span>
  <div class="lx-avatar-picker" id="<?= Response::e($idPrefix) ?>-avatar-picker">
    <?php if ($hasExternalPhoto): ?>
      <label class="lx-avatar-option" title="Tu foto de Google">
        <input type="radio" name="avatar_url" value="keep" <?= $selectedAvatar === 'keep' ? 'checked' : '' ?>>
        <span class="lx-avatar" style="background:<?= Response::e($avatarColor) ?>;">
          <img src="<?= Response::e($currentAvatar) ?>" alt="Tu foto actual" referrerpolicy="no-referrer">
        </span>
      </label>
    <?php endif; ?>

    <label class="lx-avatar-option" title="Solo inicial">
      <input type="radio" name="avatar_url" value="initial" <?= $selectedAvatar === 'initial' ? 'checked' : '' ?>>
      <span class="lx-avatar" style="background:<?= Response::e($avatarColor) ?>;"><?= Response::e($initialChar) ?></span>
    </label>

    <?php foreach (AuthService::PRESET_AVATARS as $url => $label): ?>
      <label class="lx-avatar-option" title="<?= Response::e($label) ?>">
        <input type="radio" name="avatar_url" value="<?= Response::e($url) ?>" <?= $selectedAvatar === $url ? 'checked' : '' ?>>
        <span class="lx-avatar" style="background:transparent;">
          <img src="<?= Response::e($url) ?>" alt="<?= Response::e($label) ?>">
        </span>
      </label>
    <?php endforeach; ?>
  </div>
</div>
