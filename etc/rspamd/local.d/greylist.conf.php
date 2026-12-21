<?php
$filter = \Phore\CloudTool\CloudToolTemplate::Get()->getEnvironment()['config']->getSpamFilter();
?>
enabled = <?= $filter->enabled && $filter->greylisting ? 'true' : 'false' ?>;
