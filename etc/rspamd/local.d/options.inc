# Allow two 30s ClamAV attempts within the 120s proxy timeout.
task_timeout = 90s;
soft_reject_on_timeout = true;
# Must be at least Postfix message_size_limit (102400000 bytes).
max_message = 104857600;
# Do not implicitly trust Docker or other private networks.
local_addrs = ["127.0.0.0/8", "::1/128"];
