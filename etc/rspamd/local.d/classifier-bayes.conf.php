<?php
$filter = \Phore\CloudTool\CloudToolTemplate::Get()->getEnvironment()['config']->getSpamFilter();
?>
backend = "redis";
min_learns = 200;
<?php if ($filter->enabled && $filter->autoLearn): ?>
autolearn {
    spam_threshold = 15.0;
    ham_threshold = -2.0;
    check_balance = true;
}
<?php else: ?>
autolearn = false;
<?php endif; ?>
