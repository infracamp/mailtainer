<?php
$filter = \Phore\CloudTool\CloudToolTemplate::Get()->getEnvironment()['config']->getSpamFilter();
if ($filter->enabled): ?>
reject = 15.0;
add_header = 6.0;
greylist = <?= $filter->greylisting ? '4.0' : 'null' ?>;
<?php else: ?>
# Monitor only; the independently forced antivirus actions remain active.
reject = null;
add_header = null;
greylist = null;
<?php endif; ?>
