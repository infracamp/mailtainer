# Match submission metadata, never a sender-supplied header.
MAILTAINER_AUTHENTICATED {
    type = "user";
    regexp = true;
    map = { url = "static"; data = ["/^.+$/"]; }
    score = 0.0;
}
MAILTAINER_LOOPBACK {
    type = "ip";
    map = { url = "static"; data = ["127.0.0.0/8", "::1/128"]; }
    score = 0.0;
}

<?php
$filter = \Phore\CloudTool\CloudToolTemplate::Get()->getEnvironment()['config']->getSpamFilter();
$senders = array_column($filter->exceptions, 'sender_email');
if ($senders !== []): ?>
MAILTAINER_SENDER {
    type = "selector";
    selector = "from('mime','orig'):addr.lower";
    map = { url = "static"; data = <?= json_encode($senders, JSON_THROW_ON_ERROR) ?>; }
    score = 0.0;
}
<?php endif; ?>

<?php foreach ($filter->exceptions as $i => $rule):
    if (!isset($rule['sender_domain'])) {
        continue;
    }
    $domain = $rule['sender_domain'];
?>
MAILTAINER_PARTNER_<?= $i ?> {
    type = "selector";
    selector = "from('mime'):domain.lower";
    require_symbols = "DMARC_POLICY_ALLOW";
    map = { url = "static"; data = <?= json_encode([$domain, "$domain."], JSON_THROW_ON_ERROR) ?>; }
    score = <?= json_encode($rule['score_adjustment'], JSON_THROW_ON_ERROR) ?>;
}
<?php endforeach; ?>
