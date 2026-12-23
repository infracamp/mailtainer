<?php
$filter = \Phore\CloudTool\CloudToolTemplate::Get()->getEnvironment()['config']->getSpamFilter();
$ips = [];
foreach ($filter->trustedRelays as $relay) {
    if ($relay['check_original_sender_ip']) {
        $ips[] = $relay['ip'];
    }
}
if ($ips !== []): ?>
enabled = true;
rules {
    MAILTAINER_RELAY {
        strategy = "ip_map";
        ip_map = <?= json_encode($ips, JSON_THROW_ON_ERROR) ?>;
    }
}
<?php else: ?>
enabled = false;
<?php endif; ?>
