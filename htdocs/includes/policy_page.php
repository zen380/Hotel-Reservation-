<?php
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/policies.php';
require_once __DIR__.'/favicon.php';
$policySlug=$policySlug??'';$documents=reservaPolicyDocuments();
if($policySlug!==''&&!isset($documents[$policySlug])){http_response_code(404);exit('Policy not found.');}
$policyBase=$policySlug===''?'../':'../../';$document=$documents[$policySlug]??null;
$policyTitle=$policySlug==='terms'?'RESERVA Terms of Service':($document['title']??'Policies');
$contactEmail=defined('HOTEL_EMAIL')&&filter_var(HOTEL_EMAIL,FILTER_VALIDATE_EMAIL)?HOTEL_EMAIL:null;
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= reservaPolicyEscape($policyTitle) ?> · RESERVA</title>
<?= reservaFaviconLinks($policyBase) ?>
<link rel="stylesheet" href="<?= $policyBase ?>assets/css/style.css?v=<?= time() ?>">
<?php reservaPolicyAssets($policyBase); ?>
</head><body class="rp-page rp-scope">
<a class="rp-skip" href="#policy-main">Skip to policy content</a>
<header class="rp-header"><a class="rp-brand" href="<?= $policyBase ?>"><img src="<?= $policyBase ?>assets/img/logo.png" alt="" width="34" height="34">RESERVA</a><nav aria-label="Policy navigation"><a href="<?= $policyBase ?>">Back to website</a><button type="button" data-policy-theme aria-label="Dark appearance" aria-pressed="false">Dark appearance</button></nav></header>
<main id="policy-main" class="rp-main">
<div class="rp-page-heading"><h1><?= reservaPolicyEscape($policyTitle) ?></h1><p class="rp-updated">Updated October 25, 2026</p></div>
<?php if(!$document): ?>
<div class="rp-policy-list"><p>Information about using the RESERVA academic demonstration.</p><?php foreach($documents as $slug=>$item): ?><a href="<?= reservaPolicyUrl($policyBase,$slug) ?>"><span><?= reservaPolicyEscape($item['title']) ?></span><span aria-hidden="true">↗</span></a><?php endforeach; ?></div>
<?php else: ?>
<article class="rp-document" aria-label="<?= reservaPolicyEscape($policyTitle) ?>"><p class="rp-document-intro"><?= reservaPolicyEscape($document['intro']) ?></p>
<?php foreach($document['sections'] as $section): ?><section id="<?= $section['id'] ?>"><h2><?= reservaPolicyEscape($section['title']) ?></h2>
<?php foreach($section['paragraphs']??[] as $paragraph): ?><p><?= reservaPolicyEscape($paragraph) ?></p><?php endforeach; ?>
<?php if(!empty($section['bullets'])): ?><ul><?php foreach($section['bullets'] as $bullet): ?><li><?= reservaPolicyEscape($bullet) ?></li><?php endforeach; ?></ul><?php endif; ?>
<?php if(!empty($section['table'])): ?><div class="rp-table-scroll" role="region" aria-label="<?= reservaPolicyEscape($section['title']) ?> details" tabindex="0"><table><thead><tr><?php foreach($section['table']['head'] as $label): ?><th scope="col"><?= reservaPolicyEscape($label) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach($section['table']['rows'] as $row): ?><tr><?php foreach($row as $cell): ?><td><?= reservaPolicyEscape($cell) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section><?php endforeach; ?>
<section class="rp-contact"><h2>Contact the project team</h2><p>Use the website’s published contact details for policy questions, privacy requests or help with demonstration records.</p><?php if($contactEmail): ?><a href="mailto:<?= reservaPolicyEscape($contactEmail) ?>"><?= reservaPolicyEscape($contactEmail) ?></a><?php endif; ?><a href="<?= $policyBase ?>#contact">Website contact details</a></section>
</article>
<?php endif; ?>
</main><footer class="rp-page-footer"><a href="<?= $policyBase ?>">RESERVA</a><span>Academic hotel-booking project</span><a href="<?= $policyBase ?>">Back to website <span aria-hidden="true">↗</span></a></footer>
</body></html>
