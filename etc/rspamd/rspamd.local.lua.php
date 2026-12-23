<?php
$filter = \Phore\CloudTool\CloudToolTemplate::Get()->getEnvironment()['config']->getSpamFilter();
$literal = static fn(string $s): string => json_encode($s, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
?>
local logger = require 'rspamd_logger'
local ip_module = require 'rspamd_ip'
local lua_util = require 'lua_util'
local local_name = string.lower(<?= $literal((string) MAILNAME) ?>):gsub('%.$', '')
local relays = {}

<?php foreach ($filter->trustedRelays as $relay): ?>
relays[tostring(ip_module.from_string(<?= $literal($relay['ip']) ?>))] = {
    name = <?= $literal($relay['name']) ?>,
    original = <?= $relay['check_original_sender_ip'] ? 'true' : 'false' ?>
}
<?php endforeach; ?>

local function hostname(name)
    return type(name) == 'string' and name:lower():gsub('%.$', '') or nil
end

local function valid_ip(ip)
    return ip and ip:is_valid()
end

local function smtp_peer(task)
    local ip = task:get_from_ip()
    local name = task:get_hostname()
    local label = 'peer='
    if not name or name == 'unknown' then
        name = task:get_helo()
        label = 'helo='
    end
    -- HELO is supplied by the remote client. Only reflect a bounded DNS name.
    local peer = valid_ip(ip) and tostring(ip) or 'unknown'
    if name and #name <= 120 and name:match('^[%w.-]+$') then
        peer = peer .. ' ' .. label .. name
    end
    return peer
end

if next(relays) then
    rspamd_config:register_symbol({
        name = 'MAILTAINER_RELAY',
        type = 'prefilter',
        priority = lua_util.symbols_priorities.top + 2,
        score = 0.0,
        group = 'mailtainer',
        callback = function(task)
            -- The TCP peer, not the From or Received header, grants relay trust.
            local peer = task:get_from_ip()
            local user = task:get_user()
            if not valid_ip(peer) or (user and user ~= '') then return end
            local relay = relays[tostring(peer)]
            if not relay or not relay.original then return end

            local headers = task:get_received_headers() or {}
            local index = 1
            local header = headers[index]
            -- Rspamd may synthesize the current connection header. Postfix may
            -- also supply its own Received line; never search unrelated headers.
            if header and header.flags and header.flags.artificial then
                index = index + 1
                header = headers[index]
            end
            if header and hostname(header.by_hostname) == local_name
                and valid_ip(header.real_ip) and tostring(header.real_ip) == tostring(peer) then
                index = index + 1
            end

            local source
            local previous
            -- Walk only contiguous hops added by explicitly trusted relays.
            while relay and relay.original do
                previous = headers[index]
                if not previous or hostname(previous.by_hostname) ~= relay.name
                    or not valid_ip(previous.real_ip) then
                    logger.warnx(task,
                        'mailtainer relay %s (%s): missing/invalid Received hop %s; keep SMTP peer %s',
                        relay.name, tostring(peer), index, tostring(peer))
                    return
                end
                source = previous.real_ip
                relay = relays[tostring(source)]
                index = index + 1
            end

            task:cache_set('mailtainer_smtp_peer', smtp_peer(task))
            task:set_from_ip(source)
            local helo = previous.from_hostname or ('[' .. tostring(source) .. ']')
            task:set_hostname(helo)
            task:set_helo(helo)
            task:insert_result('MAILTAINER_RELAY', 1.0, tostring(peer) .. ' -> ' .. tostring(source))
            logger.infox(task, 'mailtainer trusted relay %s: original sender IP %s',
                tostring(peer), tostring(source))
        end,
    })
end

local function register_partner(symbol, name, domain, score)
    rspamd_config:register_symbol({
        name = symbol,
        score = score,
        group = 'mailtainer',
        description = 'Mailtainer authenticated partner ' .. name,
        callback = function(task)
            local from = task:get_from('mime')
            if from and #from == 1 and hostname(from[1].domain) == domain
                and task:has_symbol('DMARC_POLICY_ALLOW') then
                task:insert_result(symbol, 1.0, name)
            end
        end,
    })
    rspamd_config:register_dependency(symbol, 'DMARC_CALLBACK')
end

<?php foreach ($filter->exceptions as $i => $rule):
    if (!isset($rule['sender_domain'])) {
        continue;
    }
?>
register_partner("MAILTAINER_PARTNER_<?= $i ?>", <?= $literal($rule['name']) ?>,
    <?= $literal($rule['sender_domain']) ?>, <?= json_encode($rule['score_adjustment'], JSON_THROW_ON_ERROR) ?>)
<?php endforeach; ?>

-- Only explain the selected DMARC rejection. Keep other SMTP replies intact.
rspamd_config:register_symbol({
    name = 'MAILTAINER_DMARC_REPLY',
    type = 'postfilter',
    flags = 'ignore_passthrough',
    priority = lua_util.symbols_priorities.low,
    score = 0.0,
    callback = function(task)
        local _, action, _, module = task:has_pre_result()
        if module == 'dmarc' and action == 'reject' and task:get_metric_action() == 'reject' then
            local relay = task:cache_get('mailtainer_smtp_peer')
            local details = ' mx=' .. local_name .. ' ip=' .. (relay or smtp_peer(task))
            if relay then
                details = details .. ' source_ip=' .. tostring(task:get_from_ip())
            end
            local qid = task:get_queue_id()
            if qid and qid:match('^%w+$') then details = details .. ' qid=' .. qid end
            local reason = 'DMARC policy rejection: no aligned SPF or DKIM pass for the From domain'
            -- Leave room for SMTP status codes and CRLF on unusually long MX names.
            if #reason + #details > 490 then
                details = details:gsub(' peer=%S+', ''):gsub(' helo=%S+', '')
            end
            task:append_message(reason .. details, 'smtp_message')
        end
    end,
})

local mime = require 'lua_mime'
local util = require 'rspamd_util'
rspamd_config:register_symbol({
    name = 'MAILTAINER_SPAM_SUBJECT',
    type = 'postfilter',
    priority = lua_util.symbols_priorities.low,
    score = 0.0,
    callback = function(task)
        if task:get_metric_action() ~= 'add header' then return end
        local subject = task:get_subject() or ''
        if subject:match('^%[SPAM%]') then return end
        local tagged = subject == '' and '[SPAM]' or '[SPAM] ' .. util.mime_header_encode(subject)
        mime.modify_headers(task, {
            remove = { Subject = 0 },
            add = { Subject = { value = tagged, order = -1 } },
        })
    end,
})
