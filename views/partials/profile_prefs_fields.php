<?php
declare(strict_types=1);

use App\Services\AuthService;
use App\Support\Response;

/**
 * Partial reutilizable para elegir visibilidad (público/privado) y avatar liviano.
 * Variables esperadas opcionales:
 * - $prefsUser: array<string, mixed>|null
 * - $prefsIdPrefix: string
 */
$u = $prefsUser ?? null;
$idPrefix = $prefsIdPrefix ?? 'prefs';
$isPublic = $u ? ((int) ($u['show_in_ranking'] ?? 1) === 1) : true;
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
<div class="lx-field">
  <span class="lx-label">Visibilidad de tu perfil</span>
  <div class="lx-vis-toggle" role="radiogroup" aria-label="Visibilidad del perfil">
    <label class="lx-vis-option">
      <input type="radio" name="profile_visibility" value="public" <?= $isPublic ? 'checked' : '' ?>>
      <span>🌐 Público <small>Visible en el Ranking</small></span>
    </label>
    <label class="lx-vis-option">
      <input type="radio" name="profile_visibility" value="private" <?= !$isPublic ? 'checked' : '' ?>>
      <span>🔒 Privado <small>Oculto del Ranking</small></span>
    </label>
  </div>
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
