<?php
$filter = \Phore\CloudTool\CloudToolTemplate::Get()->getEnvironment()['config']->getSpamFilter();
?>
enabled = <?= $filter->enabled && $filter->greylisting ? 'true' : 'false' ?>;
message = "Temporarily deferred by greylisting; please retry later";
