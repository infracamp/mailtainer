<?php
$filter = \Phore\CloudTool\CloudToolTemplate::Get()->getEnvironment()['config']->getSpamFilter();
?>
enabled = <?= $filter->enabled ? 'true' : 'false' ?>;
