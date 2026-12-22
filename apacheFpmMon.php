<?php


/**
 * Мониторинг на натоварването на Apache и PHP-FPM
 *
 * Пуска се от cron всяка минута; прави 3 замервания (на 0, 20 и 40 сек.) и за всяко
 * дописва ред в лог файла. При критични стойности праща известие в ntfy и дописва ред
 * в отделен лог (alertLogFile) - на всяко замерване, докато проблемът трае.
 *
 *   cp apacheFpmMon.php /usr/local/sbin/
 *   echo '* * * * * root /usr/bin/php /usr/local/sbin/apacheFpmMon.php >/dev/null 2>&1' > /etc/cron.d/apacheFpmMon
 *
 * Без допълнителни настройки се записват системните данни, процесите, TCP връзките
 * и опашката на FPM сокета. За останалото:
 *   - PHP-FPM: в pool.d/www.conf "pm.status_path = /status" и рестарт на php-fpm
 *     (чете се направо от сокета, не през Apache). На PHP 8 и
 *     "pm.status_listen = /run/php/fpm-status.sock", за да отговаря и когато всички деца са заети
 *   - Apache: "a2enmod status" (от 127.0.0.1 е разрешено по подразбиране) и в .htaccess
 *     на bgERP преди RewriteRule: RewriteCond %{REQUEST_URI} !=/server-status
 *
 * Полета в реда:
 *   load    load average 1/5/15 мин. / брой ядра; cpu - заетост за интервала, iow - чакане на диск,
 *           st - отнето от хипервизора; run/blk - процеси, чакащи CPU / блокирани на I/O
 *   mem     налична памет / обща; swap - зает swap; si/so - страници/сек. от/към swap
 *   disk    заето място на дяловете на diskPaths, като в df
 *   apache  процеси и сборна RSS; busy/idle работници (busy N/MaxRequestWorkers); W - пращат отговор,
 *           R - четат заявка, K - keepalive; req/s
 *   fpm     процеси, сборна RSS и на най-голямото дете; за всеки пул: act/idle деца (act N/pm.max_children),
 *           queue - заявки, чакащи свободно дете, по ss (при >0 pm.max_children не стига;
 *           тогава статусът не се иска, а пише "status busy"),
 *           maxch - удряния на pm.max_children за интервала, slow - заявки над request_slowlog_timeout; req/s
 *   tcp     връзки на уеб портовете: est, tw - TIME_WAIT, cw - CLOSE_WAIT, synr - SYN_RECV,
 *           acq - чакащи accept() от Apache
 *   long    текущи заявки над longReqSec и най-дългата от тях (без фоновите)
 *   bg      текущи фонови заявки (bgMethods) и най-дългата от тях; за тях няма известие
 * RSS е сборна, затова споделената памет (opcache) се брои по веднъж за всеки процес.
 *
 * Лимитите се четат при всяко замерване от конфигурацията на диска: на Apache от
 * /etc/apache2/apache2.conf или /etc/httpd/conf/httpd.conf с включените файлове, на FPM - от
 * конфигурацията на всеки работещ master процес. Промяна без reload влиза веднага в праговете.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$cfg = array(
    // Извън DocumentRoot: редовете съдържат URL-и на заявки
    'logFile' => '/var/log/apacheFpmMon.log',

    // Само замерванията с надхвърлен праг; '' - без отделен лог
    'alertLogFile' => '/var/log/apacheFpmMon.alert.log',

    // При надхвърляне всеки от логовете се преименува на .1
    'logMaxBytes' => 50 * 1024 * 1024,

    // Моменти на замерванията в секунди от старта
    'samples' => array(0, 20, 40),

    // Име на сървъра в известията
    'host' => gethostname(),

    // mod_status в машинен формат; '' - не се чете
    'apacheStatusUrl' => 'http://127.0.0.1/server-status?auto',

    // Сокети на FPM; празно - всички *.sock в /run/php и /run/php-fpm. Може и 'tcp://127.0.0.1:9000'
    'fpmSockets' => array(),

    // pm.status_path на пуловете; '' - не се чете
    'fpmStatusPath' => '/status',

    // Портове, на които слуша Apache
    'webPorts' => array(80, 443),

    // Заявки, по-дълги от толкова секунди, се показват в long
    'longReqSec' => 10,

    // Методи на фоновите заявки: bgERP пуска cron, Watchdog и т.н. през core_Url::start() с HEAD
    'bgMethods' => array('HEAD'),

    // ntfy топик за известията; '' - без известия
    'ntfyUrl' => 'https://ntfy.sh/',

    // Едно и също известие се повтаря най-често през толкова секунди
    'alertRepeatSec' => 600,

    // Директории, за чиито дялове се следи заетото място
    'diskPaths' => array('/var/lib/mariadb'),

    // Известието за диска се праща и записва в alertLogFile най-често през толкова секунди
    'diskRepeatSec' => 1800,

    // Прагове за известие (от стойността нагоре); 0 - без проверка.
    // 'N%' - процент от лимита в конфигурацията; ако лимитът не се намери, прагът не се проверява
    'alert' => array(
        'apacheBusy' => '70%',   // заети работници; лимит - MaxRequestWorkers
        'apacheProc' => '90%',  // процеси apache2 без главния; лимит - максималният им брой по MPM настройките.
                                 // Само когато server-status не се чете - иначе apacheBusy е по-точен
        'fpmQueue' => '10%',     // заявки, чакащи свободно FPM дете; лимит - pm.max_children на пула
        'fpmMaxChildren' => 1,   // нови удряния на pm.max_children за интервала
        'loadPerCpu' => 2,       // load average за 1 мин. на ядро
        'iowaitPct' => 40,       // % iowait
        'memAvailPct' => 40,      // налична памет под този % от общата
        'diskUsedPct' => 85,     // % заето място на дяловете на diskPaths
        'swapOutPerSec' => 200,  // страници/сек. към swap
        'longReqSec' => 120,     // най-дългата текуща заявка, сек.
        'acceptQueue' => 10,     // връзки, чакащи accept() на уеб портовете
    ),
);

// Разлики спрямо по-старо замерване (сек.) не се смятат
const MON_MAX_GAP = 120;

main($cfg);


/**
 * Прави замерванията и ги записва
 */
function main($cfg)
{
    $lock = @fopen($cfg['logFile'] . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        // Предишното пускане още работи или няма права за запис
        exit(1);
    }

    $stateFile = $cfg['logFile'] . '.state';
    $state = json_decode((string) @file_get_contents($stateFile), true);
    if (!is_array($state)) {
        $state = array();
    }

    $start = microtime(true);
    foreach ($cfg['samples'] as $offset) {
        $wait = $start + $offset - microtime(true);
        if ($wait > 0) {
            sleep((int) $wait);
            usleep((int) (($wait - (int) $wait) * 1000000));
        }

        $alerts = array();
        $line = takeSample($cfg, $state, $alerts);
        if ($alerts) {
            $line .= ' | ALERT: ' . implode('; ', $alerts);
        }
        writeLog($cfg['logFile'], $cfg['logMaxBytes'], $line);
        $toLog = withoutRecentDisk($cfg, $alerts, $state['logged'] ?? array());
        if ($toLog && $cfg['alertLogFile'] !== '') {
            // Със същия час като реда в основния лог, за да се намира лесно в него
            writeLog($cfg['alertLogFile'], $cfg['logMaxBytes'], substr($line, 0, 19) . ', ' . implode('; ', $toLog));
            foreach (array_keys($toLog) as $key) {
                $state['logged'][$key] = time();
            }
        }
        sendAlerts($cfg, $state, $alerts);

        pruneState($state);
        @file_put_contents($stateFile, json_encode($state), LOCK_EX);
    }
}


/**
 * Едно замерване - връща реда за лога и попълва $alerts
 */
function takeSample($cfg, &$state, &$alerts)
{
    $now = microtime(true);
    $thr = $cfg['alert'];
    $parts = array();

    // CPU
    $stat = readProcStat();
    $cpus = max(1, $stat['cpus']);
    $load = sys_getloadavg() ?: array(0, 0, 0);
    $prev = $state['cpu'] ?? null;
    $state['cpu'] = array($now, $stat['ticks']);
    $cpu = (is_array($prev) && $now - $prev[0] <= MON_MAX_GAP) ? cpuPct($prev[1], $stat['ticks']) : null;

    $s = sprintf('load %.2f,%.2f,%.2f/%dcpu', $load[0], $load[1], $load[2], $cpus);
    if ($cpu) {
        $s .= sprintf(' cpu %d%% iow %d%% st %d%%', round($cpu['busy']), round($cpu['iow']), round($cpu['st']));
    }
    $parts[] = $s . " run {$stat['run']} blk {$stat['blk']}";

    if ($thr['loadPerCpu'] && $load[0] >= $thr['loadPerCpu'] * $cpus) {
        $alerts['load'] = sprintf('load %.1f/%dcpu', $load[0], $cpus);
    }
    if ($thr['iowaitPct'] && $cpu && $cpu['iow'] >= $thr['iowaitPct']) {
        $alerts['iowait'] = sprintf('iowait %d%%', round($cpu['iow']));
    }

    // Памет
    $mem = readKeyValues('/proc/meminfo');
    $vm = readKeyValues('/proc/vmstat');
    $memTotal = $mem['MemTotal'] ?? 0;
    $memAvail = $mem['MemAvailable'] ?? (($mem['MemFree'] ?? 0) + ($mem['Cached'] ?? 0));
    $swapUsed = ($mem['SwapTotal'] ?? 0) - ($mem['SwapFree'] ?? 0);
    $si = counterDelta($state, 'pswpin', $vm['pswpin'] ?? null, $now);
    $so = counterDelta($state, 'pswpout', $vm['pswpout'] ?? null, $now);

    $s = 'mem avail ' . fmtMb($memAvail) . '/' . fmtGb($memTotal) . ' swap ' . fmtMb($swapUsed);
    if ($si && $so) {
        $s .= sprintf(' si/so %d/%d', round($si[0] / $si[1]), round($so[0] / $so[1]));
    }
    $parts[] = $s;

    if ($thr['memAvailPct'] && $memTotal > 0 && 100 * $memAvail / $memTotal < $thr['memAvailPct']) {
        $alerts['mem'] = sprintf('mem avail %d%%', round(100 * $memAvail / $memTotal));
    }
    if ($thr['swapOutPerSec'] && $so && $so[0] / $so[1] >= $thr['swapOutPerSec']) {
        $alerts['swap'] = sprintf('swap out %d p/s', round($so[0] / $so[1]));
    }

    // Диск
    foreach ($cfg['diskPaths'] as $path) {
        $used = readDiskUsedPct($path);
        $parts[] = "disk {$path} " . (($used === null) ? 'n/a' : $used . '%');
        if ($thr['diskUsedPct'] && $used !== null && $used >= $thr['diskUsedPct']) {
            $alerts['disk:' . $path] = "disk {$path} {$used}% used";
        }
    }

    // Apache
    $procs = readProcs();
    $ap = $procs['apache'];
    $s = "apache {$ap['n']} proc " . fmtMb($ap['rss']);
    $st = null;
    if ($cfg['apacheStatusUrl'] !== '') {
        $st = fetchStatus($state, 'apache', $now, function () use ($cfg) {
            return readApacheStatus($cfg['apacheStatusUrl']);
        });
    }
    $lim = ($ap['n'] || is_array($st)) ? readApacheLimits(is_array($st) ? ($st['ServerMPM'] ?? '') : '') : null;
    $ofLim = $lim ? '/' . $lim['workers'] : '';
    if (is_array($st)) {
        $sb = count_chars($st['Scoreboard'] ?? '', 1);
        $busy = (int) ($st['BusyWorkers'] ?? 0);
        $s .= sprintf(
            ' busy %d%s idle %d W%d R%d K%d',
            $busy,
            $ofLim,
            $st['IdleWorkers'] ?? 0,
            $sb[ord('W')] ?? 0,
            $sb[ord('R')] ?? 0,
            $sb[ord('K')] ?? 0
        );
        $acc = counterDelta($state, 'apache:acc', isset($st['Total Accesses']) ? (float) $st['Total Accesses'] : null, $now);
        if ($acc) {
            $s .= sprintf(' %.1f req/s', $acc[0] / $acc[1]);
        }
        $t = threshold($thr['apacheBusy'], $lim['workers'] ?? 0);
        if ($t && $busy >= $t) {
            $alerts['apacheBusy'] = "apache busy {$busy}{$ofLim}";
        }
    } elseif ($st !== null) {
        $s .= ' status ' . $st;
        if ($st === 'no answer') {
            $alerts['apacheStatus'] = 'apache status no answer';
        }
    }
    $parts[] = $s;

    // Без server-status заетостта се съди по процесите
    $children = max(0, $ap['n'] - 1);
    $t = is_array($st) ? 0 : threshold($thr['apacheProc'], $lim['procs'] ?? 0);
    if ($t && $children >= $t) {
        $alerts['apacheProc'] = "apache {$children}" . ($lim ? '/' . $lim['procs'] : '') . ' proc';
    }

    // PHP-FPM
    $long = array('n' => 0, 'sec' => 0, 'method' => '', 'uri' => '', 'bg' => 0, 'bgSec' => 0, 'bgUri' => '');
    $fp = $procs['fpm'];
    $sockets = fpmSockets($cfg, $state);
    if ($fp['n'] || $sockets) {
        $queues = readUnixListenQueues();
        $fpmConf = readFpmConf($procs['fpmMasters']);
        $pools = array();
        foreach ($sockets as $addr) {
            $path = (strncmp($addr, 'unix://', 7) === 0) ? substr($addr, 7) : '';
            $conf = $fpmConf[fpmKey($addr)] ?? null;
            $pool = array(
                'name' => $conf['name'] ?? (($path !== '') ? basename($path) : $addr),
                'max' => $conf['max'] ?? 0,
                'queue' => $queues[$path] ?? 0,
                'st' => null,
                'err' => '',
            );
            // Пулът на сокета от последното успешно четене
            $known = $state['fpmPool'][$addr] ?? null;
            $id = is_array($known) ? $known[0] : $addr;
            if (is_array($known)) {
                $pool['name'] = $known[1];
            }

            if ($cfg['fpmStatusPath'] !== '') {
                if ($pool['queue'] > 0) {
                    // Всички деца са заети: заявката за статус само би чакала и би увеличила опашката
                    $pool['err'] = 'busy';
                } else {
                    $st = fetchStatus($state, 'fpm:' . $addr, $now, function () use ($addr, $cfg) {
                        return readFpmStatus($addr, $cfg['fpmStatusPath']);
                    });
                    if (is_array($st)) {
                        $pool['name'] = $st['pool']['pool'] ?? $pool['name'];
                        $pool['st'] = $st;
                        $pool['queue'] = max($pool['queue'], (int) ($st['pool']['listen queue'] ?? 0));
                        $id = $pool['name'] . '|' . ($st['pool']['start time'] ?? '');
                        $state['fpmPool'][$addr] = array($id, $pool['name']);
                    } else {
                        $pool['err'] = $st;
                    }
                }
            }

            if (isset($pools[$id])) {
                // Същият пул и през сокета от pm.status_listen
                $pools[$id]['queue'] = max($pools[$id]['queue'], $pool['queue']);
                $pools[$id]['max'] = max($pools[$id]['max'], $pool['max']);
                if (!$pools[$id]['st'] && $pool['st']) {
                    $pools[$id]['st'] = $pool['st'];
                    $pools[$id]['name'] = $pool['name'];
                }
            } else {
                $pools[$id] = $pool;
            }
        }

        $s = "fpm {$fp['n']} proc " . fmtMb($fp['rss']) . ' (max ' . fmtMb($fp['max']) . ')';
        foreach ($pools as $pool) {
            $name = $pool['name'];
            $ofMax = $pool['max'] ? '/' . $pool['max'] : '';
            $ps = $name;
            $st = $pool['st'];
            if ($st) {
                $p = $st['pool'];
                $key = 'fpm:' . $name . ':' . ($p['start time'] ?? '');
                $ps .= sprintf(' act %d%s idle %d', $p['active processes'] ?? 0, $ofMax, $p['idle processes'] ?? 0);
                $ps .= ' queue ' . $pool['queue'];

                $mc = counterDelta($state, $key . ':maxch', (float) ($p['max children reached'] ?? 0), $now);
                $slow = counterDelta($state, $key . ':slow', (float) ($p['slow requests'] ?? 0), $now);
                $acc = counterDelta($state, $key . ':acc', (float) ($p['accepted conn'] ?? 0), $now);
                if ($mc) {
                    $ps .= ' maxch +' . (int) $mc[0];
                }
                if ($slow) {
                    $ps .= ' slow +' . (int) $slow[0];
                }
                if ($acc) {
                    $ps .= sprintf(' %.1f req/s', $acc[0] / $acc[1]);
                }
                if ($thr['fpmMaxChildren'] && $mc && $mc[0] >= $thr['fpmMaxChildren']) {
                    $alerts['fpmMaxCh:' . $name] = "fpm {$name} max_children +" . (int) $mc[0];
                }
                collectLong($st['procs'], $cfg, $long);
            } else {
                $ps .= ' queue ' . $pool['queue'];
                if ($pool['err'] !== '') {
                    $ps .= ' status ' . $pool['err'];
                }
                if ($pool['err'] === 'no answer') {
                    $alerts['fpmStatus:' . $name] = "fpm {$name} status no answer";
                }
            }
            $t = threshold($thr['fpmQueue'], $pool['max']);
            if ($t && $pool['queue'] >= $t) {
                $alerts['fpmQueue:' . $name] = "fpm {$name} queue {$pool['queue']}" . ($pool['max'] ? " (max_children {$pool['max']})" : '');
            }
            $s .= ', ' . $ps;
        }
        $parts[] = $s;
    }

    // TCP
    $tcp = readTcp($cfg['webPorts']);
    $parts[] = sprintf('tcp est %d tw %d cw %d synr %d acq %d', $tcp['est'], $tcp['tw'], $tcp['cw'], $tcp['synr'], $tcp['acq']);
    if ($thr['acceptQueue'] && $tcp['acq'] >= $thr['acceptQueue']) {
        $alerts['acceptQueue'] = "accept queue {$tcp['acq']}";
    }

    // Дълги заявки
    if ($long['n']) {
        $parts[] = sprintf(
            'long %d >%ds, max %.1fs %s %s',
            $long['n'],
            $cfg['longReqSec'],
            $long['sec'],
            $long['method'],
            shortUri($long['uri'], true)
        );
        if ($thr['longReqSec'] && $long['sec'] >= $thr['longReqSec']) {
            // Без query string - ntfy топикът е публичен
            $alerts['long'] = sprintf('request %ds %s', round($long['sec']), shortUri($long['uri'], false));
        }
    }
    if ($long['bg']) {
        // Без query string - там може да има токени
        $parts[] = sprintf('bg %d, max %.1fs %s', $long['bg'], $long['bgSec'], shortUri($long['bgUri'], false));
    }

    return date('Y-m-d H:i:s', (int) $now) . ', ' . implode(' | ', $parts);
}


/**
 * Тиковете на CPU, брой ядра и процеси от /proc/stat
 */
function readProcStat()
{
    $res = array('ticks' => array(), 'cpus' => 0, 'run' => 0, 'blk' => 0);
    foreach ((@file('/proc/stat', FILE_IGNORE_NEW_LINES) ?: array()) as $l) {
        // Редът intr е огромен и не ни трябва
        if (strncmp($l, 'cpu', 3) !== 0 && strncmp($l, 'procs_', 6) !== 0) {
            continue;
        }
        $c = preg_split('/\s+/', trim($l));
        if ($c[0] === 'cpu') {
            $res['ticks'] = array_map('floatval', array_slice($c, 1, 8));
        } elseif (preg_match('/^cpu\d+$/', $c[0])) {
            $res['cpus']++;
        } elseif ($c[0] === 'procs_running') {
            $res['run'] = (int) ($c[1] ?? 0);
        } elseif ($c[0] === 'procs_blocked') {
            $res['blk'] = (int) ($c[1] ?? 0);
        }
    }

    return $res;
}


/**
 * Проценти заетост, iowait и steal между две четения на /proc/stat
 */
function cpuPct($prev, $cur)
{
    // user nice system idle iowait irq softirq steal
    $d = array();
    for ($i = 0; $i < 8; $i++) {
        $d[$i] = ($cur[$i] ?? 0) - ($prev[$i] ?? 0);
    }
    $total = array_sum($d);
    if ($total <= 0) {
        return null;
    }

    return array(
        'busy' => 100 * ($total - $d[3] - $d[4]) / $total,
        'iow' => 100 * $d[4] / $total,
        'st' => 100 * $d[7] / $total,
    );
}


/**
 * Числата от /proc/meminfo (kB) или /proc/vmstat
 */
function readKeyValues($file)
{
    $res = array();
    foreach ((@file($file, FILE_IGNORE_NEW_LINES) ?: array()) as $l) {
        if (preg_match('/^(\w+):?\s+(\d+)/', $l, $m)) {
            $res[$m[1]] = (float) $m[2];
        }
    }

    return $res;
}


/**
 * Заетото място в % на дяла на директория, както го показва df; null - няма такава
 */
function readDiskUsedPct($path)
{
    $out = array();
    @exec('df -P ' . escapeshellarg($path) . ' 2>/dev/null', $out);

    return preg_match('/\s(\d+)%\s/', $out[1] ?? '', $m) ? (int) $m[1] : null;
}


/**
 * Брой процеси и RSS (kB) на Apache и PHP-FPM; конфигурационните файлове на FPM master процесите
 */
function readProcs()
{
    $res = array(
        'apache' => array('n' => 0, 'rss' => 0, 'max' => 0),
        'fpm' => array('n' => 0, 'rss' => 0, 'max' => 0),
        'fpmMasters' => array(),
    );

    $out = array();
    @exec('ps -ww -e -o rss=,comm=,args= 2>/dev/null', $out);
    foreach ($out as $l) {
        $c = preg_split('/\s+/', trim($l), 3);
        if (count($c) < 2) {
            continue;
        }
        if (preg_match('/^php-fpm: master process \((.+)\)\s*$/', $c[2] ?? '', $m)) {
            $res['fpmMasters'][$m[1]] = true;
        }
        if ($c[1] === 'apache2' || $c[1] === 'httpd') {
            $k = 'apache';
        } elseif (strncmp($c[1], 'php-fpm', 7) === 0) {
            $k = 'fpm';
        } else {
            continue;
        }
        $rss = (int) $c[0];
        $res[$k]['n']++;
        $res[$k]['rss'] += $rss;
        $res[$k]['max'] = max($res[$k]['max'], $rss);
    }

    return $res;
}


/**
 * Състояния на TCP връзките на уеб портовете и опашката им за accept()
 */
function readTcp($ports)
{
    $hexPorts = array();
    foreach ($ports as $port) {
        $hexPorts[sprintf('%04X', $port)] = true;
    }

    $res = array('est' => 0, 'tw' => 0, 'cw' => 0, 'synr' => 0, 'acq' => 0);
    foreach (array('/proc/net/tcp', '/proc/net/tcp6') as $file) {
        $h = @fopen($file, 'r');
        if (!$h) {
            continue;
        }
        fgets($h);
        while (($l = fgets($h)) !== false) {
            // sl local_address rem_address st tx_queue:rx_queue ...
            $c = preg_split('/\s+/', trim($l));
            if (count($c) < 5 || !isset($hexPorts[substr($c[1], strrpos($c[1], ':') + 1)])) {
                continue;
            }
            switch ($c[3]) {
                case '01':
                    $res['est']++;
                    break;
                case '03':
                    $res['synr']++;
                    break;
                case '06':
                    $res['tw']++;
                    break;
                case '08':
                    $res['cw']++;
                    break;
                case '0A':
                    // За LISTEN rx_queue е броят чакащи accept() връзки
                    $res['acq'] += hexdec(substr($c[4], strpos($c[4], ':') + 1));
                    break;
            }
        }
        fclose($h);
    }

    return $res;
}


/**
 * Опашките на слушащите unix сокети: realpath => чакащи връзки
 * Работи и когато всички FPM деца са заети, и когато статусът на FPM е изключен
 */
function readUnixListenQueues()
{
    $res = array();
    $out = array();
    @exec('ss -Hxl 2>/dev/null', $out);
    foreach ($out as $l) {
        // [Netid] State Recv-Q Send-Q Path Inode ...
        $c = preg_split('/\s+/', trim($l));
        $i = array_search('LISTEN', $c, true);
        $path = ($i === false) ? '' : ($c[$i + 3] ?? '');
        if ($path !== '' && $path[0] === '/') {
            $res[realpath($path) ?: $path] = (int) $c[$i + 1];
        }
    }

    return $res;
}


/**
 * Адресите на FPM сокетите
 */
function fpmSockets($cfg, $state)
{
    if (!empty($cfg['fpmSockets'])) {
        return $cfg['fpmSockets'];
    }

    $res = array();
    $files = array_merge(glob('/run/php/*.sock') ?: array(), glob('/run/php-fpm/*.sock') ?: array());
    foreach ($files as $file) {
        // php-fpm.sock е линк към сокета на версията
        $real = realpath($file);
        if ($real !== false) {
            $res['unix://' . $real] = true;
        }
    }

    // Спрян FPM изтрива сокетите си, а познатите от последния час трябва да дадат известие
    foreach (array_keys($state['fpmPool'] ?? array()) as $addr) {
        $res[$addr] = true;
    }

    return array_keys($res);
}


/**
 * Пуловете от конфигурацията на работещите FPM: fpmKey(адрес) => array('name' => пул, 'max' => pm.max_children)
 */
function readFpmConf($masters)
{
    $res = array();
    foreach (array_keys($masters) as $file) {
        $pools = array();
        $section = 'global';
        fpmConfWalk($file, dirname($file), $pools, $section, 0);
        foreach ($pools as $name => $kv) {
            foreach (array('listen', 'pm.status_listen') as $k) {
                $addr = str_replace('$pool', $name, $kv[$k] ?? '');
                if ($addr !== '') {
                    $res[fpmKey($addr)] = array('name' => $name, 'max' => (int) ($kv['pm.max_children'] ?? 0));
                }
            }
        }
    }

    return $res;
}


/**
 * Обхожда конфигурационен файл на FPM с включените в него и събира настройките на пуловете
 */
function fpmConfWalk($file, $confDir, &$pools, &$section, $depth)
{
    foreach ((($depth > 5) ? false : @file($file, FILE_IGNORE_NEW_LINES)) ?: array() as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === ';' || $l[0] === '#') {
            continue;
        }
        if (preg_match('/^\[([^\]]+)\]/', $l, $m)) {
            $section = trim($m[1]);
            continue;
        }
        if (!preg_match('/^([\w.\[\]-]+)\s*=\s*(.*)$/', $l, $m)) {
            continue;
        }
        $key = strtolower($m[1]);
        $val = $m[2];
        if ($val !== '' && ($val[0] === '"' || $val[0] === "'")) {
            $end = strpos($val, $val[0], 1);
            $val = ($end === false) ? substr($val, 1) : substr($val, 1, $end - 1);
        } else {
            $val = trim(preg_replace('/;.*$/', '', $val));
        }

        if ($key === 'include') {
            // Относителният път е от prefix на FPM: /usr в Debian, /usr/local в официалния Docker образ
            $prefixes = (($val[0] ?? '') === '/') ? array('') : array($confDir . '/', '/usr/', '/usr/local/');
            foreach ($prefixes as $prefix) {
                $files = glob($prefix . $val) ?: array();
                if ($files) {
                    foreach ($files as $f) {
                        fpmConfWalk($f, $confDir, $pools, $section, $depth + 1);
                    }
                    break;
                }
            }
        } elseif (strtolower($section) !== 'global') {
            $pools[$section][$key] = $val;
        }
    }
}


/**
 * Адрес на FPM за сравнение между сокет и конфигурация: unix:<realpath> или tcp:<порт>
 */
function fpmKey($addr)
{
    $addr = preg_replace('#^(unix|tcp)://#', '', $addr);
    if ($addr === '') {
        return '';
    }
    if ($addr[0] === '/') {
        return 'unix:' . (realpath($addr) ?: $addr);
    }
    $p = strrpos($addr, ':');

    return 'tcp:' . (($p === false) ? $addr : substr($addr, $p + 1));
}


/**
 * Чете статус страница, като я изключва за час, ако не отговаря като такава
 * Връща масив с данните или 'no answer' / 'n/a'
 */
function fetchStatus(&$state, $key, $now, $read)
{
    if ($now < ($state['skip'][$key] ?? 0)) {
        return 'n/a';
    }

    $res = $read();
    if (is_array($res)) {
        $state['seen'][$key] = $now;

        return $res;
    }

    // Работеше доскоро - значи сега е претоварено или спряно
    if ($res === false && $now - ($state['seen'][$key] ?? 0) < 3600) {
        return 'no answer';
    }
    $state['skip'][$key] = $now + 3600;

    return 'n/a';
}


/**
 * mod_status в машинен формат; false - няма отговор, null - не е статус страница
 */
function readApacheStatus($url)
{
    $ctx = stream_context_create(array('http' => array(
        'timeout' => 3,
        'follow_location' => 0,
        'ignore_errors' => true,
    )));
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        return false;
    }
    if (strpos($body, 'BusyWorkers:') === false) {
        return null;
    }

    $res = array();
    foreach (explode("\n", $body) as $l) {
        $p = explode(':', $l, 2);
        if (count($p) == 2) {
            $res[trim($p[0])] = trim($p[1]);
        }
    }

    return $res;
}


/**
 * Лимитите на Apache от конфигурацията: array('workers' => MaxRequestWorkers, 'procs' => макс. процеси) или null
 * $mpm е от server-status; без него се взима от LoadModule
 */
function readApacheLimits($mpm)
{
    // Debian търси относителните пътища от /etc/apache2, RHEL - от ServerRoot /etc/httpd
    $ctx = null;
    foreach (array('/etc/apache2/apache2.conf' => '/etc/apache2', '/etc/httpd/conf/httpd.conf' => '/etc/httpd') as $main => $root) {
        if (is_readable($main)) {
            $ctx = array('root' => $root, 'mpm' => strtolower($mpm), 'stack' => array(), 'v' => array());
            apacheConfWalk($main, $ctx, 0);
            break;
        }
    }
    if (!$ctx) {
        return null;
    }

    // Стойностите по подразбиране и ограниченията са като в Apache 2.4
    $v = $ctx['v'];
    if ($ctx['mpm'] === 'prefork') {
        $workers = max(1, min($v['maxrequestworkers'] ?? 256, $v['serverlimit'] ?? 256));

        return array('workers' => $workers, 'procs' => $workers);
    }
    if ($ctx['mpm'] !== 'event' && $ctx['mpm'] !== 'worker') {
        return null;
    }
    $tpc = max(1, min($v['threadsperchild'] ?? 25, $v['threadlimit'] ?? 64));
    $procs = max(1, min(intdiv($v['maxrequestworkers'] ?? 400, $tpc), $v['serverlimit'] ?? 16));

    return array('workers' => $procs * $tpc, 'procs' => $procs);
}


/**
 * Обхожда конфигурационен файл на Apache с включените в него и събира MPM настройките
 */
function apacheConfWalk($file, &$ctx, $depth)
{
    $text = ($depth > 10) ? false : @file_get_contents($file);
    if ($text === false) {
        return;
    }

    // Ред, завършващ с \, продължава на следващия
    $text = preg_replace('/\\\\\r?\n/', ' ', $text);
    foreach (explode("\n", $text) as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === '#') {
            continue;
        }
        if (strncmp($l, '</', 2) === 0) {
            array_pop($ctx['stack']);
            continue;
        }
        if (preg_match('/^<(\w+)\s*([^>]*)>/', $l, $m)) {
            $ctx['stack'][] = (strcasecmp($m[1], 'IfModule') === 0) ? apacheIfModule(trim($m[2], " \t\"'"), $ctx['mpm']) : true;
            continue;
        }
        if (in_array(false, $ctx['stack'], true)) {
            continue;
        }

        $p = preg_split('/\s+/', $l, 2);
        $name = strtolower($p[0]);
        $arg = trim($p[1] ?? '', " \t\"'");
        if ($name === 'maxclients') {
            $name = 'maxrequestworkers';
        }
        switch ($name) {
            case 'serverroot':
                $ctx['root'] = rtrim($arg, '/');
                break;
            case 'loadmodule':
                if ($ctx['mpm'] === '' && preg_match('/^mpm_(\w+?)_module\b/', $arg, $m)) {
                    $ctx['mpm'] = $m[1];
                }
                break;
            case 'include':
            case 'includeoptional':
                $pattern = ($arg !== '' && $arg[0] === '/') ? $arg : $ctx['root'] . '/' . $arg;
                if (is_dir($pattern)) {
                    $pattern .= '/*';
                }
                foreach (glob($pattern) ?: array() as $f) {
                    if (is_file($f)) {
                        apacheConfWalk($f, $ctx, $depth + 1);
                    }
                }
                break;
            case 'maxrequestworkers':
            case 'threadsperchild':
            case 'threadlimit':
            case 'serverlimit':
                $ctx['v'][$name] = (int) $arg;
                break;
        }
    }
}


/**
 * Дали важи <IfModule $name>: проверяват се само MPM модулите, другите се приемат за заредени
 */
function apacheIfModule($name, $mpm)
{
    $neg = ($name !== '' && $name[0] === '!');
    if (!preg_match('/^(?:mod_)?(?:mpm_)?(event|worker|prefork)(?:\.c|_module)$/i', ltrim($name, '!'), $m)) {
        return true;
    }
    $on = (strtolower($m[1]) === $mpm);

    return $neg ? !$on : $on;
}


/**
 * Пълният статус на FPM пул (текстов формат); false - няма отговор, null - не е статус страница
 */
function readFpmStatus($addr, $path)
{
    $body = fcgiGet($addr, $path, 'full');
    if ($body === false) {
        return false;
    }
    if (strpos($body, 'listen queue:') === false) {
        return null;
    }

    $res = array('pool' => array(), 'procs' => array());
    $blocks = preg_split('/\n\*{5,}\n/', str_replace("\r", '', $body));
    foreach ($blocks as $i => $block) {
        $kv = array();
        foreach (explode("\n", $block) as $l) {
            $p = explode(':', $l, 2);
            if (count($p) == 2) {
                $kv[strtolower(trim($p[0]))] = trim($p[1]);
            }
        }
        if ($i == 0) {
            $res['pool'] = $kv;
        } else {
            $res['procs'][] = $kv;
        }
    }

    return $res;
}


/**
 * Текущите заявки над longReqSec и най-дългата от тях
 */
function collectLong($procs, $cfg, &$long)
{
    foreach ($procs as $proc) {
        $uri = $proc['request uri'] ?? '';
        // Idle показва продължителността на предишната заявка; пропуска се и самата статус заявка
        if (($proc['state'] ?? 'Idle') === 'Idle' || strpos($uri, $cfg['fpmStatusPath']) === 0) {
            continue;
        }
        $sec = (float) ($proc['request duration'] ?? 0) / 1000000;
        $method = $proc['request method'] ?? '';
        if (in_array($method, $cfg['bgMethods'], true)) {
            $long['bg']++;
            if ($sec > $long['bgSec']) {
                $long['bgSec'] = $sec;
                $long['bgUri'] = $uri;
            }
            continue;
        }
        if ($sec < $cfg['longReqSec']) {
            continue;
        }
        $long['n']++;
        if ($sec > $long['sec']) {
            $long['sec'] = $sec;
            $long['method'] = $method;
            $long['uri'] = $uri;
        }
    }
}


/**
 * /index.php?virtual_url=Ctr/act&x=1 -> /Ctr/act?x=1
 */
function shortUri($uri, $withQuery)
{
    $parts = explode('?', $uri, 2);
    $path = $parts[0];
    $params = array();
    parse_str($parts[1] ?? '', $params);
    if (isset($params['virtual_url']) && is_string($params['virtual_url'])) {
        $path = '/' . ltrim($params['virtual_url'], '/');
        unset($params['virtual_url']);
    }
    if ($withQuery && $params) {
        $path .= '?' . http_build_query($params);
    }

    return (strlen($path) > 150) ? substr($path, 0, 150) . '...' : $path;
}


/**
 * GET заявка към FastCGI сървър; false - няма отговор, иначе тялото на отговора
 */
function fcgiGet($addr, $script, $query, $timeout = 3)
{
    $fp = @stream_socket_client($addr, $errNo, $errStr, $timeout);
    if (!$fp) {
        return false;
    }
    stream_set_timeout($fp, $timeout);

    $params = array(
        'GATEWAY_INTERFACE' => 'FastCGI/1.0',
        'REQUEST_METHOD' => 'GET',
        'SCRIPT_NAME' => $script,
        'SCRIPT_FILENAME' => $script,
        'REQUEST_URI' => $script . '?' . $query,
        'QUERY_STRING' => $query,
        'SERVER_PROTOCOL' => 'HTTP/1.1',
        'SERVER_SOFTWARE' => 'apacheFpmMon',
        'SERVER_NAME' => 'localhost',
        'SERVER_ADDR' => '127.0.0.1',
        'SERVER_PORT' => '80',
        'REMOTE_ADDR' => '127.0.0.1',
    );
    $body = '';
    foreach ($params as $name => $value) {
        $body .= fcgiLen(strlen($name)) . fcgiLen(strlen($value)) . $name . $value;
    }

    // BEGIN_REQUEST (RESPONDER, без keep-alive), PARAMS, край на PARAMS, празен STDIN
    $req = fcgiRecord(1, pack('nCx5', 1, 0)) . fcgiRecord(4, $body) . fcgiRecord(4, '') . fcgiRecord(5, '');
    if (@fwrite($fp, $req) !== strlen($req)) {
        fclose($fp);

        return false;
    }

    $out = '';
    $ended = false;
    while (($head = fcgiRead($fp, 8)) !== false) {
        $h = unpack('Cver/Ctype/nid/nlen/Cpad', $head);
        $content = $h['len'] ? fcgiRead($fp, $h['len']) : '';
        if ($content === false || ($h['pad'] && fcgiRead($fp, $h['pad']) === false)) {
            break;
        }
        if ($h['type'] == 6) {
            $out .= $content;
        } elseif ($h['type'] == 3) {
            $ended = true;
            break;
        }
    }
    fclose($fp);

    if (!$ended) {
        return false;
    }

    // Махаме CGI хедърите
    $pos = strpos($out, "\r\n\r\n");

    return ($pos === false) ? $out : substr($out, $pos + 4);
}


/**
 * FastCGI запис с id 1
 */
function fcgiRecord($type, $content)
{
    return pack('CCnnCx', 1, $type, 1, strlen($content), 0) . $content;
}


/**
 * Дължина на име/стойност в FastCGI PARAMS
 */
function fcgiLen($len)
{
    return ($len < 128) ? chr($len) : pack('N', $len | 0x80000000);
}


/**
 * Чете точно $len байта; false при timeout или затворена връзка
 */
function fcgiRead($fp, $len)
{
    $buf = '';
    while (strlen($buf) < $len) {
        $chunk = fread($fp, $len - strlen($buf));
        if ($chunk === false || $chunk === '') {
            return false;
        }
        $buf .= $chunk;
    }

    return $buf;
}


/**
 * Прагът като число: 'N%' е процент от $limit, а при неизвестен лимит - 0 (без проверка)
 */
function threshold($value, $limit)
{
    if (!is_string($value) || substr($value, -1) !== '%') {
        return (float) $value;
    }

    return ($limit > 0) ? max(1, round((float) $value * $limit / 100)) : 0;
}


/**
 * Нарастването на брояч от предишното замерване: array(разлика, секунди) или null
 */
function counterDelta(&$state, $key, $value, $now)
{
    if ($value === null) {
        return null;
    }

    $prev = $state['cnt'][$key] ?? null;
    $state['cnt'][$key] = array($now, $value);
    if (!is_array($prev)) {
        return null;
    }

    $dt = $now - $prev[0];

    // Намален брояч - рестарт на услугата
    if ($dt <= 0 || $dt > MON_MAX_GAP || $value < $prev[1]) {
        return null;
    }

    return array($value - $prev[1], $dt);
}


/**
 * Маха остарелите записи от състоянието
 */
function pruneState(&$state)
{
    $now = microtime(true);
    foreach ($state['cnt'] ?? array() as $k => $v) {
        if ($now - ($v[0] ?? 0) > MON_MAX_GAP) {
            unset($state['cnt'][$k]);
        }
    }
    foreach ($state['skip'] ?? array() as $k => $t) {
        if ($t < $now) {
            unset($state['skip'][$k]);
        }
    }
    foreach ($state['seen'] ?? array() as $k => $t) {
        if ($now - $t > 3600) {
            unset($state['seen'][$k]);
        }
    }
    foreach (array_keys($state['fpmPool'] ?? array()) as $addr) {
        if (!isset($state['seen']['fpm:' . $addr])) {
            unset($state['fpmPool'][$addr]);
        }
    }
    foreach (array('alerted', 'logged') as $type) {
        foreach ($state[$type] ?? array() as $k => $t) {
            if ($now - $t > 86400) {
                unset($state[$type][$k]);
            }
        }
    }
}


/**
 * Маха известията за диска, повторени преди по-малко от diskRepeatSec; $last - кога е било всяко последно
 */
function withoutRecentDisk($cfg, $alerts, $last)
{
    foreach (array_keys($alerts) as $key) {
        if (strncmp($key, 'disk:', 5) === 0 && time() - ($last[$key] ?? 0) < $cfg['diskRepeatSec']) {
            unset($alerts[$key]);
        }
    }

    return $alerts;
}


/**
 * Праща известие, ако има ново или отдавна неповтаряно
 */
function sendAlerts($cfg, &$state, $alerts)
{
    $alerts = withoutRecentDisk($cfg, $alerts, $state['alerted'] ?? array());
    if (!$alerts || $cfg['ntfyUrl'] === '') {
        return;
    }

    $now = time();
    $isNew = false;
    foreach (array_keys($alerts) as $key) {
        // Останалите тук известия за диска вече са за повторение
        if (strncmp($key, 'disk:', 5) === 0 || $now - ($state['alerted'][$key] ?? 0) >= $cfg['alertRepeatSec']) {
            $isNew = true;
        }
    }
    if (!$isNew) {
        return;
    }

    // -f: HTTP грешка от ntfy не се брои за изпратено известие
    $cmd = 'curl -sf -m 5'
        . ' -H ' . escapeshellarg('Title: ' . $cfg['host'] . ' apache/php-fpm')
        . ' -H ' . escapeshellarg('Priority: high')
        . ' -d ' . escapeshellarg(implode("\n", $alerts))
        . ' ' . escapeshellarg($cfg['ntfyUrl']) . ' >/dev/null 2>&1';
    $out = array();
    $code = 1;
    exec($cmd, $out, $code);
    if ($code === 0) {
        foreach (array_keys($alerts) as $key) {
            $state['alerted'][$key] = $now;
        }
    }
}


/**
 * Дописва ред в лога, като го ротира при нужда
 */
function writeLog($file, $maxBytes, $line)
{
    clearstatcache(true, $file);
    if ($maxBytes > 0 && @filesize($file) > $maxBytes) {
        @rename($file, $file . '.1');
    }
    if (@file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
        fwrite(STDERR, "Cannot write {$file}\n");
    }
}


function fmtMb($kb)
{
    return round($kb / 1024) . 'M';
}


function fmtGb($kb)
{
    return sprintf('%.1fG', $kb / 1048576);
}
