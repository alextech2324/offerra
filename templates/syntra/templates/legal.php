<?php
require __DIR__ . '/../includes/header.php';
$legalKey = $page;
$doc = $langData['legal'][$legalKey] ?? $langData['legal']['privacy'];
$email = defined('SITE_EMAIL') && SITE_EMAIL !== '' ? (string) SITE_EMAIL : 'support@example.com';

if (! function_exists('syntra_legal_inline')) {
    function syntra_legal_inline(string $text, string $email): string
    {
        $escaped = e($text);
        $escaped = str_replace(e($email), '<a href="mailto:'.e($email).'">'.e($email).'</a>', $escaped);

        return preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $escaped) ?? $escaped;
    }
}
?>
<article class="panel prose">
  <p class="eyebrow"><?= e($langData['legal']['eyebrow'] ?? 'Legal') ?></p>
  <h1><?= e($doc['title']) ?></h1>
  <p><?= e($doc['updated']) ?></p>
  <?php if (!empty($doc['intro'])): ?>
  <p><?= syntra_legal_inline((string) $doc['intro'], $email) ?></p>
  <?php endif; ?>
  <?php foreach ($doc['sections'] as $section): ?>
    <?php if (($section['h'] ?? '') !== ''): ?>
    <h2><?= e($section['h']) ?></h2>
    <?php endif; ?>
    <?php if (isset($section['p']) && !isset($section['blocks'])): ?>
    <p><?= syntra_legal_inline((string) $section['p'], $email) ?></p>
    <?php endif; ?>
    <?php foreach (($section['blocks'] ?? []) as $block):
        $type = $block['type'] ?? 'p';
        if ($type === 'ul'): ?>
    <ul>
      <?php foreach (($block['items'] ?? []) as $item): ?>
      <li><?= syntra_legal_inline((string) $item, $email) ?></li>
      <?php endforeach; ?>
    </ul>
    <?php else: ?>
    <p><?= syntra_legal_inline((string) ($block['text'] ?? $block['p'] ?? ''), $email) ?></p>
    <?php endif; endforeach; ?>
  <?php endforeach; ?>
</article>
<?php require __DIR__ . '/../includes/footer.php'; ?>
