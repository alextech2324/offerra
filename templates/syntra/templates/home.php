<?php
require __DIR__ . '/../includes/header.php';
$h = $langData['hero'];
$howto = $langData['howto'];
$voices = $langData['voices'];
$faq = $langData['faq'];
$join = $langData['join'];
$feat = $langData['features'];
$titleWords = preg_split('/\s+/', trim((string) $h['title'])) ?: [];
$titleAccent = (string) array_pop($titleWords);
$titleLead = implode(' ', $titleWords);
$star = '<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M10 1.8 12.4 7l5.6.5-4.2 3.7 1.3 5.5L10 14.2 4.9 16.7 6.2 11.2 2 7.5 7.6 7 10 1.8z"/></svg>';
$person = '<svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="16" cy="11" r="4.5"/><path d="M7.5 26c1.4-4.6 4.4-6.8 8.5-6.8s7.1 2.2 8.5 6.8" stroke-linecap="round"/></svg>';
?>
<section class="hero">
  <div class="hero-split">
    <div class="hero-copy">
      <p class="promo"><span class="promo-tag"><?= e($h['promo']) ?></span></p>
      <h1><?= e($titleLead) ?> <span><?= e($titleAccent) ?></span></h1>
      <p class="hero-lede"><?= e($h['lead']) ?></p>
      <div class="rating">
        <div class="rating-faces" aria-hidden="true">
          <img src="<?= e(public_url('assets/img/avatar-a.jpg')) ?>" alt="">
          <img src="<?= e(public_url('assets/img/avatar-b.jpg')) ?>" alt="">
          <img src="<?= e(public_url('assets/img/avatar-c.jpg')) ?>" alt="">
        </div>
        <div>
          <p><?= e($h['rating']) ?></p>
          <p class="rating-stars" role="img" aria-label="4.7 out of 5 stars"><?= $star.$star.$star.$star.$star ?></p>
        </div>
      </div>
    </div>
    <?php
      $formId = 'lead-form';
      $wrapId = 'lead-form-wrap';
      $formHeading = $h['form_title'] ?? '';
      require __DIR__ . '/../includes/lead-form.php';
    ?>
  </div>

  <div class="tape" aria-label="<?= e($langData['tape']['aria'] ?? 'Sample market quotes') ?>">
    <?php foreach (array_slice(bg_quotes(), 0, 6) as $quote): ?>
    <span>
      <b><?= e($quote['pair']) ?></b>
      <?= e($quote['price']) ?>
      <i class="<?= !empty($quote['up']) ? 'up' : 'down' ?>"><?= e($quote['change']) ?></i>
    </span>
    <?php endforeach; ?>
  </div>

  <div class="feature-grid">
    <a class="glass-card" href="<?= e(lang_path($lang, 'product')) ?>">
      <h2 class="card-title"><span><?= e($feat[0]['n']) ?></span><?= e($feat[0]['title']) ?></h2>
      <div class="synergy" aria-hidden="true">
        <div class="synergy-people">
          <span class="avatar"><?= $person ?></span>
          <span class="avatar"><?= $person ?></span>
          <span class="avatar"><?= $person ?></span>
        </div>
        <svg class="synergy-lines" viewBox="0 0 260 64" fill="none">
          <path d="M21 2 C21 28 130 28 130 62" stroke="#8d7bff" stroke-opacity="0.75"/>
          <path d="M130 2 V62" stroke="#8d7bff" stroke-opacity="0.75"/>
          <path d="M239 2 C239 28 130 28 130 62" stroke="#8d7bff" stroke-opacity="0.75"/>
        </svg>
        <div class="trader">
          <span class="avatar avatar-lg"><?= $person ?></span>
          <span class="trader-label"><?= e($feat[0]['mark']) ?></span>
        </div>
      </div>
    </a>

    <a class="glass-card card-copy" href="<?= e(lang_path($lang, 'offer')) ?>">
      <h2 class="card-title"><span><?= e($feat[1]['n']) ?></span><?= e($feat[1]['title']) ?></h2>
      <p><?= e($feat[1]['text']) ?></p>
      <div class="copy-foot" aria-hidden="true">
        <div class="copy-pill">
          <span class="mini-icon">
            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4"><path d="M2 12 V8M6 12V5M10 12V7M14 12V3" stroke-linecap="round"/></svg>
          </span>
          <?= e($feat[1]['pill']) ?>
          <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4"><path d="M4 8h8M8 4l4 4-4 4" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </div>
        <div class="mini-stat">
          <div class="mini-stat-top"><span><?= e($feat[1]['stat']) ?></span><strong>+26.4%</strong></div>
          <svg class="spark" viewBox="0 0 132 42" fill="none">
            <path d="M2 32 C16 30 18 22 30 24 C44 26 46 14 60 16 C74 18 78 10 92 12 C106 14 112 6 130 8" stroke="#a894ff" stroke-width="1.6" stroke-linecap="round"/>
            <path d="M2 32 C16 30 18 22 30 24 C44 26 46 14 60 16 C74 18 78 10 92 12 C106 14 112 6 130 8 V42 H2 Z" fill="#8d7bff" fill-opacity="0.16"/>
          </svg>
        </div>
      </div>
    </a>

    <a class="glass-card" href="<?= e(lang_path($lang, 'product')) ?>">
      <h2 class="card-title"><span><?= e($feat[2]['n']) ?></span><?= e($feat[2]['title']) ?></h2>
      <div class="graph" aria-hidden="true">
        <svg class="wires" viewBox="0 0 340 210" fill="none">
          <path d="M78 48 C130 58 150 90 168 118" stroke="#8d7bff" stroke-opacity="0.7"/>
          <path d="M250 36 C220 70 200 90 176 116" stroke="#8d7bff" stroke-opacity="0.7"/>
          <path d="M286 108 C240 116 210 122 184 128" stroke="#8d7bff" stroke-opacity="0.7"/>
          <path d="M176 136 C196 160 214 168 236 176" stroke="#8d7bff" stroke-opacity="0.45"/>
          <circle cx="78" cy="48" r="2" fill="#c4b6ff"/>
          <circle cx="250" cy="36" r="2" fill="#c4b6ff"/>
          <circle cx="286" cy="108" r="2" fill="#c4b6ff"/>
        </svg>
        <span class="chip" style="left:4%; top:12%">ETH <b>+4.8%</b></span>
        <span class="chip" style="right:8%; top:4%">XRP <b>+1.6%</b></span>
        <span class="chip" style="right:2%; top:42%">BTC <b>+12.2%</b></span>
        <span class="hub" style="left:42%; top:52%">
          <img src="<?= e(public_url('assets/icons/mark.svg')) ?>" width="36" height="36" alt="" aria-hidden="true">
        </span>
      </div>
    </a>
  </div>
</section>

<section class="section">
  <div class="wrap">
    <div class="section-head center">
      <p class="eyebrow"><?= e($howto['eyebrow']) ?></p>
      <h2><?= e($howto['title']) ?></h2>
      <p><?= e($howto['lead']) ?></p>
    </div>
    <div class="steps">
      <?php foreach ($howto['steps'] as $i => $step): ?>
      <article class="panel step">
        <span><?= e(str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT)) ?></span>
        <h3><?= e($step['title']) ?></h3>
        <p><?= e($step['text']) ?></p>
      </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="section flush">
  <div class="wrap">
    <div class="section-head">
      <p class="eyebrow"><?= e($voices['eyebrow']) ?></p>
      <h2><?= e($voices['title']) ?></h2>
      <p><?= e($voices['lead'] ?? '') ?></p>
    </div>
    <div class="notes">
      <?php foreach (array_slice($voices['items'], 0, 3) as $voice): ?>
      <article class="panel note">
        <h3><?= e($voice['place']) ?></h3>
        <p><?= e($voice['quote']) ?></p>
        <p class="note-meta"><?= e($voice['name']) ?></p>
      </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="section flush">
  <div class="narrow">
    <div class="section-head center">
      <p class="eyebrow"><?= e($faq['eyebrow']) ?></p>
      <h2><?= e($faq['title']) ?></h2>
    </div>
    <?php foreach (array_slice($faq['items'], 0, 4) as $item): ?>
    <details class="panel faq">
      <summary><?= e($item['q']) ?></summary>
      <p><?= e($item['a']) ?></p>
    </details>
    <?php endforeach; ?>
    <p class="more-link"><a href="<?= e(lang_path($lang, 'faq')) ?>"><?= e($faq['more']) ?></a></p>
  </div>
</section>

<section class="section flush">
  <div class="wrap">
    <div class="panel cta">
      <p class="eyebrow"><?= e($join['eyebrow']) ?></p>
      <h2><?= e($join['title']) ?></h2>
      <p><?= e($join['lead']) ?></p>
      <?php
        $formId = 'lead-form-join';
        $wrapId = 'lead-form-join-wrap';
        $formHeading = '';
        require __DIR__ . '/../includes/lead-form.php';
      ?>
    </div>
  </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
