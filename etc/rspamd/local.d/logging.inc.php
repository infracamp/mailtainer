type = "syslog";
facility = "mail";
level = "<?= DEBUG ? 'debug' : 'info' ?>";
log_severity = true;
log_urls = false;
log_re_cache = false;
log_format = "qid=$qid mid=$mid ip=$ip user=$user action=$action score=[$scores] symbols=[$symbols_scores] len=$len time=$time_real dns=$dns_req";
