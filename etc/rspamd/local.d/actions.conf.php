<?php
$filter = \Phore\CloudTool\CloudToolTemplate::Get()->getEnvironment()['config']->getSpamFilter();
?>
# Spam scores never reject mail. DMARC and antivirus actions are independent.
reject = null;
<?php if ($filter->enabled): ?>
add_header = 6.0;
greylist = <?= $filter->greylisting ? '4.0' : 'null' ?>;
<?php else: ?>
# Monitor only; the independently forced antivirus actions remain active.
add_header = null;
greylist = null;
<?php endif; ?>
