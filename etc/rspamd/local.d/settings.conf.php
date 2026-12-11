# Mailtainer per-user exceptions; generated from mailtainer-cfg.yml.
<?php
$filter = \Phore\CloudTool\CloudToolTemplate::Get()->getEnvironment()['config']->getSpamFilter();

foreach ($filter->exceptions as $i => $rule):
    if (!isset($rule['smtp_user'])) {
        continue;
    }
    $checks = $rule['disable_checks'];
    $groups = [];
    if (in_array('spf', $checks, true)) {
        $groups[] = 'spf';
    }
    if (in_array('ip_reputation', $checks, true)) {
        // The native RBL group also covers some domain reputation checks.
        $groups[] = 'rbl';
    }
    $greylist = in_array('greylisting', $checks, true);
?>
# <?= $rule['name'] . "\n" ?>
mailtainer_user_<?= $i ?> {
    priority = high;
    authenticated = true;
    user = <?= json_encode($rule['smtp_user'], JSON_THROW_ON_ERROR) ?>;
    apply {
<?php if ($groups !== []): ?>
        groups_disabled = <?= json_encode($groups, JSON_THROW_ON_ERROR) ?>;
<?php endif; ?>
<?php if ($greylist): ?>
        symbols_disabled = ["GREYLIST_CHECK", "GREYLIST_SAVE"];
        actions {
            greylist = null;
        }
<?php endif; ?>
    }
}
<?php endforeach; ?>
