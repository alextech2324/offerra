<?php
require_once __DIR__ . '/includes/config.php';

$page_title = page_title_lead('Offer');
$page_description = 'Start with ' . SITE_NAME . ' from ' . MIN_DEPOSIT . ' ' . CURRENCY . '. Tools to follow stocks and crypto. Results are not promised.';
$page_canonical = page_url('offer.php');
$active_page = 'offer';
$schema_extra = ['breadcrumb' => [
  ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => page_url()],
  ['@type' => 'ListItem', 'position' => 2, 'name' => 'Offer', 'item' => page_url('offer.php')],
]];

require_once __DIR__ . '/includes/head.php';
require_once __DIR__ . '/includes/header.php';
?>

<main>
  <section class="page-hero">
    <div class="container">
      <p class="eyebrow">Offer</p>
      <h1>Get to know <?= e(SITE_NAME) ?> from <?= MIN_DEPOSIT ?> <?= CURRENCY ?></h1>
      <p class="lead">A desk, a portfolio view, assisted notes. You confirm. Results are not promised.</p>
    </div>
  </section>

  <section class="section">
    <div class="container" style="max-width: 900px; margin-inline: auto;">
      <div class="specs-table" style="margin-bottom: 2rem;">
        <div class="specs-row specs-row-highlight">
          <div class="specs-label">Starter access</div>
          <div class="specs-value"><strong><?= MIN_DEPOSIT ?> <?= CURRENCY ?></strong> minimum deposit · Full desk · Assisted analysis · 24/7 support</div>
        </div>
        <div class="specs-row">
          <div class="specs-label">What's included</div>
          <div class="specs-value">Live charts, multi-market access, portfolio tracker, guided onboarding</div>
        </div>
        <div class="specs-row">
          <div class="specs-label">Funding</div>
          <div class="specs-value">Card, bank transfer, PayPal, e-wallets</div>
        </div>
        <div class="specs-row">
          <div class="specs-label">Withdrawals</div>
          <div class="specs-value">Anytime · 1–3 business days · Fees shown upfront</div>
        </div>
        <div class="specs-row">
          <div class="specs-label">Devices</div>
          <div class="specs-value">Web, tablet, mobile — no download required</div>
        </div>
      </div>

      <div class="form-card form-card-accent" style="max-width: 480px; margin-inline: auto;">
        <?php
        $form_id = 'offer-form';
        $form_heading = 'Leave a short note. We will reply.';
        require __DIR__ . '/includes/form.php';
        ?>
      </div>
    </div>
  </section>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
