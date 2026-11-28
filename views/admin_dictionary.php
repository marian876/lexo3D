<?php
declare(strict_types=1);

use App\Support\Response;
use App\Support\Session;

$csrf = Session::csrfToken();
?>
<div style="max-width:760px;margin:0 auto;display:flex;flex-direction:column;gap:16px;">
  <div class="lx-card" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
    <div>
      <span class="lx-chip lx-chip-gold">Administración</span>
      <h1 style="margin:6px 0 2px;font-size:1.55rem;font-weight:900;">Diccionario español</h1>
      <p class="lx-hint" style="margin:0;">Palabras activas en <code>database/words_es.txt</code>: <strong class="tabular-nums"><?= (int) $dictCount ?></strong></p>
    </div>
    <a href="/perfil" class="lx-btn lx-btn-cream lx-btn-sm">← Volver al perfil</a>
  </div>

  <div class="lx-card" style="display:flex;flex-direction:column;gap:12px;">
    <h2 style="margin:0;font-size:1.1rem;font-weight:900;">🔍 Consultar si una palabra existe</h2>
    <form action="/admin/diccionario" method="get" style="display:flex;gap:10px;flex-wrap:wrap;">
      <input
        type="text"
        name="buscar"
        value="<?= Response::e($searchResult['query'] ?? '') ?>"
        placeholder="Ej: relámpago"
        class="lx-input"
        style="flex:1;min-width:180px;"
      >
      <button type="submit" class="lx-btn lx-btn-indigo">Buscar</button>
    </form>
    <?php if ($searchResult !== null): ?>
      <div class="lx-card-soft" style="font-weight:800;">
        <?php if ($searchResult['exists']): ?>
          <span style="color:var(--lx-emerald);">✓ "<?= Response::e($searchResult['query']) ?>" ya existe en el diccionario.</span>
        <?php else: ?>
          <span style="color:var(--lx-amber);">✕ "<?= Response::e($searchResult['query']) ?>" no figura todavía en el diccionario.</span>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <div class="lx-card" style="display:flex;flex-direction:column;gap:12px;">
    <h2 style="margin:0;font-size:1.1rem;font-weight:900;">➕ Agregar nuevas palabras</h2>
    <p class="lx-hint" style="margin:0;">Podés pegar una lista separada por saltos de línea, comas o espacios. Las repetidas se omiten automáticamente.</p>
    <form action="/admin/diccionario" method="post" style="display:flex;flex-direction:column;gap:12px;">
      <input type="hidden" name="csrf_token" value="<?= Response::e($csrf) ?>">
      <textarea
        name="words"
        rows="6"
        required
        placeholder="mate&#10;asado&#10;empanada&#10;fútbol"
        class="lx-input"
        style="resize:vertical;font-family:var(--lx-font);"
      ></textarea>
      <button type="submit" class="lx-btn lx-btn-coral lx-btn-lg">Guardar en el diccionario</button>
    </form>
  </div>
</div>
