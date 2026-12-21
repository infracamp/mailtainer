<?php
$filter = \Phore\CloudTool\CloudToolTemplate::Get()->getEnvironment()['config']->getSpamFilter();
if ($filter->enabled): ?>
actions {
    reject = "reject";
    quarantine = "add header";
}
<?php else: ?>
# Continue verification and reporting, without forced DMARC actions.
actions {};
<?php endif; ?>
