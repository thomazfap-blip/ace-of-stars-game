<?php
// Ace of Stars Game: ranking, níveis, estoque de drinques e cadastro por e-mail.
// Os dados ficam fora da pasta pública (o deploy automático do GitHub não apaga).
//
// GET  ranking.php?id=XYZ                      -> placar geral/semanal + perfil do jogador
// POST {a:'game', id, name, av, pts, ...}      -> soma uma partida
// POST {a:'gift', id}                         -> resgata o presente de lançamento dos StarPicks (uma vez)
// POST {a:'buy', id, item:'beer'|'jack'|'cat'|'mid'|'dark'} -> compra com StarPicks
// POST {a:'use', id, item:'beer'|'jack'|'cat'|'dark'} -> gasta um drinque ou uma bola de cristal do estoque
// POST {a:'discover', id, game}              -> o jogador descobriu um desafio bônus (convite no fim da partida)
// POST {a:'ministart', id, game, pay}        -> começa um desafio: 1 grátis por dia (em qualquer jogo); depois, pay=true desconta MINI_COST pontos
// POST {a:'minidone', id, game, win}          -> fim do desafio; se ganhou, sorteia um prêmio
// POST {a:'code', id, email, lang}             -> manda código de confirmação pro e-mail
// POST {a:'verify', id, email, code, optin, src, name, av, lang} -> liga o aparelho à conta

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const FANS = 'fans@staraceband.com';
const TESTERS = ['thomazfap@gmail.com'];
const LV_PTS  = [0, 50, 150, 300, 600];
const LV_BEER = [0, 1, 1, 0, 2];
const LV_JACK = [0, 0, 0, 1, 1];
// Mystical Cat: libera no Palco (ganha 1 bola de presente) e dá +1 bola a cada vitória, até 3 no estoque
const CAT_LV = 3; const CAT_WINS = 1; const CAT_MAX = 3;
// Dark Side: libera na Lenda (ganha 1 de presente) e dá +1 a cada 3 vitórias, até 3 no estoque
// Desafios da banda: 1 tentativa por dia em cada um; quem ganha leva um prêmio sorteado
const MINI_GAMES = ['kart' => 25, 'fish' => 25, 'surf' => 25, 'yoga' => 25, 'tennis' => 10, 'gh_rim' => 30, 'gh_nash' => 30, 'gh_real' => 30, 'gh_mars' => 30, 'gh_blue' => 30];               // jogo => segundos mínimos de partida
// StarPicks: a moeda do jogo. Ganha jogando, gasta em desafio extra e na loja
const MINI_COST = 20;                             // StarPicks pra jogar de novo um desafio no mesmo dia
const PICK_GAME = 2; const PICK_WIN = 5; const PICK_NAIL_MAX = 0; const PICK_DAY = 5; const PICK_LEVEL = 25; const PICK_MINI = 5;
const SHOP = ['beer' => 60, 'jack' => 120, 'cat' => 200, 'mid' => 250, 'dark' => 400];
// presente de lançamento dos StarPicks: quem já tinha esses pontos quando a moeda chegou
const GIFT_TIERS = [600 => 300, 300 => 150, 100 => 60]; const GIFT_TESTER = 1000;
const MINI_PRIZES = ['beer' => 60, 'jack' => 25, 'cat' => 12, 'mid' => 8, 'dark' => 3];
const DRINK_MAX = 3;                              // prêmio de drinque só entra se tiver menos que isso
const DARK_LV = 4; const DARK_WINS = 3; const DARK_MAX = 3;
const MID_MAX = 3; const MID_SPECIAL_PTS = 1000;   // Right In The Middle: presente ao liberar a Banda Especial, desafios bônus e loja

$dir = dirname(__DIR__, 2) . '/ace-of-stars-ranking';
if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
}
$rankFile = $dir . '/ranking.json';
$playFile = $dir . '/players.json';

function out($d, $code = 200) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function week_key() { return gmdate('o-\WW', time() - 3 * 3600); }
function clean_id($s) { return substr(preg_replace('/[^a-zA-Z0-9-]/', '', (string)$s), 0, 64); }
function clean_name($s) {
    $s = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$s)));
    $s = mb_substr($s, 0, 14);
    return $s === '' ? 'Ace' : $s;
}
function clean_av($s) { return substr(preg_replace('/[^0-9-]/', '', (string)$s), 0, 40); }
function clamp($v, $lo, $hi) { return max($lo, min($hi, (int)$v)); }
function jload($f) { $r = @file_get_contents($f); $d = $r ? json_decode($r, true) : null; return is_array($d) ? $d : []; }
function jsave($f, $d) { $t = $f . '.tmp'; file_put_contents($t, json_encode($d, JSON_UNESCAPED_UNICODE)); rename($t, $f); }
function level_of($pts) { $l = 0; foreach (LV_PTS as $i => $p) if ($pts >= $p) $l = $i; return $l; }
function earned($lvl, $arr) { $s = 0; for ($i = 0; $i <= $lvl; $i++) $s += $arr[$i]; return $s; }
function mask_email($e) { [$u, $d] = explode('@', $e, 2); return mb_substr($u, 0, 1) . '•••@' . $d; }

function norm(&$R, &$P) {
    foreach (['all', 'weeks'] as $k) if (!isset($R[$k]) || !is_array($R[$k])) $R[$k] = [];
    foreach (['links', 'acc', 'inv', 'codes', 'cat', 'dark', 'mid', 'mini', 'disc', 'picks', 'pday'] as $k) if (!isset($P[$k]) || !is_array($P[$k])) $P[$k] = [];
}
function day_key() { return gmdate('Y-m-d', time() - 3 * 3600); }
function mini_free($P, $key) { return ($P['mini'][$key]['_free'] ?? '') !== day_key(); }
// na primeira vez depois do lançamento, anota quem já tinha pontos pra ganhar o presente
function gift_snap($R, &$P, $playFile) {
    if (isset($P['giftSnap'])) return;
    $P['giftSnap'] = [];
    foreach ($R['all'] as $k => $row) foreach (GIFT_TIERS as $min => $n) if (($row['pts'] ?? 0) >= $min) { $P['giftSnap'][$k] = $n; break; }
    jsave($playFile, $P);
}
function gift_due($P, $key, $tester) {
    if (isset($P['gift'][$key])) return 0;
    if ($tester) return GIFT_TESTER;
    return (int)($P['giftSnap'][$key] ?? 0);
}
function picks_of($P, $key) { return (int)($P['picks'][$key] ?? 0); }
function picks_add(&$P, $key, $n) { $P['picks'][$key] = max(0, picks_of($P, $key) + $n); }
function key_for($P, $id) { return $P['links'][$id] ?? $id; }
// poderes guardados por jogador: n = no estoque, w = vitórias contando pra próxima, g = já ganhou o presente
function pow_of($P, $pw, $key) { return $P[$pw][$key] ?? ['n' => 0, 'w' => 0, 'g' => 0]; }
function cat_of($P, $key) { return pow_of($P, 'cat', $key); }
function merge_pow(&$P, $pw, $max, $from, $to) {
    if (!isset($P[$pw][$from])) return;
    $a = $P[$pw][$from]; $b = $P[$pw][$to] ?? null;
    $P[$pw][$to] = $b ? ['n' => min($max, $a['n'] + $b['n']), 'w' => max($a['w'], $b['w']), 'g' => max($a['g'], $b['g'])] : $a;
    unset($P[$pw][$from]);
}
// passa tudo de um jogador (pontos, estoque, poderes, StarPicks) pra outro
function absorb(&$R, &$P, $from, $to) {
    merge_row($R['all'], $from, $to);
    foreach ($R['weeks'] as $wk => $m) { merge_row($m, $from, $to); $R['weeks'][$wk] = $m; }
    if (isset($P['inv'][$from])) {
        $u = $P['inv'][$to] ?? ['b' => 0, 'j' => 0];
        $u['b'] += $P['inv'][$from]['b'] ?? 0; $u['j'] += $P['inv'][$from]['j'] ?? 0;
        $P['inv'][$to] = $u; unset($P['inv'][$from]);
    }
    merge_cat($P, $from, $to);
    if (isset($P['picks'][$from])) { picks_add($P, $to, $P['picks'][$from]); unset($P['picks'][$from]); }
    if (isset($P['disc'][$from])) { $P['disc'][$to] = array_values(array_unique(array_merge($P['disc'][$to] ?? [], $P['disc'][$from]))); unset($P['disc'][$from]); }
    foreach ($P['links'] as $d => $k) if ($k === $from) $P['links'][$d] = $to;
}
// conserto único: devolve pra conta de um jogador as linhas soltas do ranking com o nome dele, e manda um relatório pro fans@
function repair_once(&$R, &$P, $rankFile, $playFile, $tag, $email, $names) {
    if (!empty($P['fix'][$tag])) return;
    $acct = 'u' . substr(sha1(strtolower($email)), 0, 16);
    if (!isset($P['acc'][$acct])) return;
    $want = array_map(function ($n) { return mb_strtolower(trim($n)); }, $names);
    $before = $R['all'][$acct]['pts'] ?? 0;
    $keys = [];
    foreach (array_merge([$R['all']], array_values($R['weeks'])) as $m) foreach ($m as $k => $r)
        if ($k !== $acct && !isset($P['acc'][$k]) && in_array(mb_strtolower(trim($r['name'] ?? '')), $want, true)) $keys[$k] = $R['all'][$k]['pts'] ?? 0;
    // o personagem que ele criou (nome e bonequinho) é o da linha solta com mais pontos
    $best = null; foreach ($keys as $k => $p) if (isset($R['all'][$k]) && (!$best || $p > ($R['all'][$best]['pts'] ?? 0))) $best = $k;
    $char = $best ? ['name' => $R['all'][$best]['name'], 'av' => $R['all'][$best]['av'] ?? ''] : null;
    foreach ($keys as $k => $p) absorb($R, $P, $k, $acct);
    if ($char) {
        $P['acc'][$acct]['name'] = $char['name'];
        if ($char['av'] !== '') $P['acc'][$acct]['av'] = $char['av'];
        $rows = [&$R['all']]; foreach ($R['weeks'] as $wk => $m) $rows[] = &$R['weeks'][$wk];
        foreach ($rows as &$m) if (isset($m[$acct])) { $m[$acct]['name'] = $char['name']; if ($char['av'] !== '') $m[$acct]['av'] = $char['av']; }
        unset($m, $rows);
    }
    if (!isset($P['fix'])) $P['fix'] = [];
    $P['fix'][$tag] = time();
    jsave($rankFile, $R); jsave($playFile, $P);
    $similar = [];
    foreach ($R['all'] as $k => $r) if (stripos($r['name'] ?? '', $names[0]) !== false || stripos($names[0], $r['name'] ?? '-') !== false) $similar[] = ($r['name'] ?? '?') . ' — ' . ($r['pts'] ?? 0) . ' pts' . ($k === $acct ? ' (conta dele)' : '');
    $body = "Conserto de pontos: $email (" . implode(', ', $names) . ")\n\n"
          . "Pontos da conta antes: $before\nPontos da conta agora: " . ($R['all'][$acct]['pts'] ?? 0) . "\n"
          . "Personagem devolvido: " . ($char ? $char['name'] . ($char['av'] !== '' ? ' (com o bonequinho)' : ' (sem bonequinho salvo)') : 'nenhum') . "\n"
          . "Linhas soltas juntadas: " . count($keys) . ($keys ? ' (' . implode(', ', array_map(function ($p) { return "$p pts"; }, $keys)) . ')' : '') . "\n\n"
          . "Linhas parecidas no ranking geral:\n" . ($similar ? implode("\n", $similar) : '(nenhuma)') . "\n"
          . "Aparelhos ligados à conta: " . count(array_filter($P['links'], function ($k) use ($acct) { return $k === $acct; })) . "\n";
    send_mail(FANS, "[ACE OF STARS GAME] Conserto de pontos: " . $names[0], $body);
}
function merge_cat(&$P, $from, $to) { merge_pow($P, 'cat', CAT_MAX, $from, $to); merge_pow($P, 'dark', DARK_MAX, $from, $to); merge_pow($P, 'mid', MID_MAX, $from, $to); }
// depois de cada partida: presente ao chegar no nível e +1 a cada N vitórias. Devolve [ganhou, primeira vez]
function pow_after_game(&$P, $pw, $key, $lvl, $needLv, $wins, $max, $win) {
    if ($lvl < $needLv) return [false, false];
    $c = pow_of($P, $pw, $key); $got = false; $first = false;
    if (!$c['g']) { $c['g'] = 1; if ($c['n'] < $max) { $c['n']++; $got = true; $first = true; } }
    elseif ($win && $c['n'] < $max) { $c['w']++; if ($c['w'] >= $wins) { $c['w'] = 0; $c['n']++; $got = true; } }
    $P[$pw][$key] = $c;
    return [$got, $first];
}

function add_game(&$map, $key, $g) {
    $r = $map[$key] ?? ['pts' => 0, 'wins' => 0, 'games' => 0, 'nailed' => 0, 'hands' => 0, 'mz' => 0];
    $r['name'] = $g['name'];
    if ($g['av'] !== '') $r['av'] = $g['av'];
    foreach (['pts', 'nailed', 'hands', 'mz'] as $f) $r[$f] += $g[$f];
    $r['wins'] += $g['win']; $r['games'] += 1; $r['t'] = time();
    $map[$key] = $r;
}
function merge_row(&$map, $from, $to) {
    if (!isset($map[$from])) return;
    $a = $map[$from]; $b = $map[$to] ?? null;
    if ($b) {
        foreach (['pts', 'wins', 'games', 'nailed', 'hands', 'mz'] as $f) $b[$f] = ($b[$f] ?? 0) + ($a[$f] ?? 0);
        if (($a['t'] ?? 0) > ($b['t'] ?? 0)) { $b['name'] = $a['name']; if (!empty($a['av'])) $b['av'] = $a['av']; $b['t'] = $a['t']; }
        $map[$to] = $b;
    } else $map[$to] = $a;
    unset($map[$from]);
}
function board($map, $me, $all) {
    $rows = [];
    foreach ($map as $k => $r) { $r['me'] = ($k === $me); $r['lv'] = level_of($all[$k]['pts'] ?? 0); $rows[] = $r; }
    usort($rows, function ($a, $b) { return $b['pts'] !== $a['pts'] ? $b['pts'] <=> $a['pts'] : $b['wins'] <=> $a['wins']; });
    $out = []; $mine = null;
    foreach ($rows as $i => $r) {
        $p = ['pos' => $i + 1, 'name' => $r['name'], 'av' => $r['av'] ?? '', 'lv' => $r['lv'], 'pts' => $r['pts'], 'wins' => $r['wins'],
              'games' => $r['games'], 'acc' => $r['hands'] ? (int)round(100 * $r['nailed'] / $r['hands']) : 0, 'mz' => $r['mz'], 'me' => $r['me']];
        if ($i < 50) $out[] = $p;
        if ($r['me']) $mine = $p;
    }
    return ['top' => $out, 'me' => $mine, 'total' => count($rows)];
}
function profile($R, $P, $key) {
    $pts = $R['all'][$key]['pts'] ?? 0; $lv = level_of($pts);
    $used = $P['inv'][$key] ?? ['b' => 0, 'j' => 0];
    $acc = $P['acc'][$key] ?? null;
    // contas de teste: tudo liberado e estoque cheio (o ranking continua com os pontos reais)
    if ($acc && in_array($acc['email'], TESTERS, true)) {
        return ['pts' => max($pts, 5000), 'level' => 4, 'next' => null, 'beer' => 9, 'jack' => 9, 'cat' => 9, 'catW' => 0, 'dark' => 9, 'darkW' => 0, 'mid' => 9, 'midW' => 0, 'tester' => true, 'miniFree' => mini_free($P, $key), 'miniCost' => MINI_COST, 'picks' => 999999, 'gift' => gift_due($P, $key, true), 'shop' => SHOP, 'disc' => array_keys(MINI_GAMES),
                'linked' => true, 'email' => mask_email($acc['email']), 'name' => $acc['name'] ?? null, 'av' => $acc['av'] ?? null];
    }
    return ['pts' => $pts, 'level' => $lv, 'next' => LV_PTS[$lv + 1] ?? null,
            'beer' => max(0, earned($lv, LV_BEER) - ($used['b'] ?? 0)), 'jack' => max(0, earned($lv, LV_JACK) - ($used['j'] ?? 0)),
            'cat' => cat_of($P, $key)['n'], 'catW' => cat_of($P, $key)['w'],
            'dark' => pow_of($P, 'dark', $key)['n'], 'darkW' => pow_of($P, 'dark', $key)['w'],
            'mid' => pow_of($P, 'mid', $key)['n'], 'midW' => pow_of($P, 'mid', $key)['w'],
            'miniFree' => mini_free($P, $key), 'miniCost' => MINI_COST, 'picks' => picks_of($P, $key), 'gift' => gift_due($P, $key, false), 'shop' => SHOP, 'disc' => array_values($P['disc'][$key] ?? []),
            'linked' => (bool)$acc, 'email' => $acc ? mask_email($acc['email']) : null,
            'name' => $acc['name'] ?? null, 'av' => $acc['av'] ?? null];
}
function full($R, $P, $key) {
    $wk = week_key();
    return ['all' => board($R['all'], $key, $R['all']), 'week' => board($R['weeks'][$wk] ?? [], $key, $R['all']), 'weekKey' => $wk, 'profile' => profile($R, $P, $key)];
}
// Envio pelo Gmail do fans@ (SMTP). A senha de app fica em public_html/ace-mail.php, fora do GitHub:
//   <?php define('ACE_SMTP_USER','fans@staraceband.com'); define('ACE_SMTP_PASS','xxxx xxxx xxxx xxxx');
$cfg = dirname(__DIR__) . '/ace-mail.php';
if (is_file($cfg)) include_once $cfg;

function smtp_send($to, $subj, $body, $replyTo = null, $html = null) {
    $user = ACE_SMTP_USER; $pass = str_replace(' ', '', ACE_SMTP_PASS);
    $fp = @stream_socket_client('ssl://smtp.gmail.com:465', $en, $es, 15);
    if (!$fp) return false;
    stream_set_timeout($fp, 15);
    $read = function () use ($fp) { $d = ''; while (($l = fgets($fp, 1024)) !== false) { $d .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $d; };
    $cmd = function ($c, $ok) use ($fp, $read) { if ($c !== null) fwrite($fp, $c . "\r\n"); $r = $read(); return strpos($r, (string)$ok) === 0; };
    $ok = $cmd(null, 220) && $cmd('EHLO staraceband.com', 250) && $cmd('AUTH LOGIN', 334)
        && $cmd(base64_encode($user), 334) && $cmd(base64_encode($pass), 235)
        && $cmd("MAIL FROM:<$user>", 250) && $cmd("RCPT TO:<$to>", 250) && $cmd('DATA', 354);
    if ($ok) {
        $h = "From: StarAce <$user>\r\nTo: <$to>\r\nSubject: =?UTF-8?B?" . base64_encode($subj) . "?=\r\n"
           . "Date: " . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@staraceband.com>\r\n"
           . ($replyTo ? "Reply-To: <$replyTo>\r\n" : '')
           . "MIME-Version: 1.0\r\n";
        if ($html !== null) {
            $b = 'ace' . bin2hex(random_bytes(8));
            $h .= "Content-Type: multipart/alternative; boundary=\"$b\"\r\n";
            $msg = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body))
                 . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--";
        } else {
            $h .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n";
            $msg = chunk_split(base64_encode($body));
        }
        fwrite($fp, $h . "\r\n" . $msg . "\r\n.\r\n");
        $ok = strpos($read(), '250') === 0;
    }
    @fwrite($fp, "QUIT\r\n"); fclose($fp);
    return $ok;
}
function send_mail($to, $subj, $body, $replyTo = null, $html = null) {
    if (defined('ACE_SMTP_USER') && defined('ACE_SMTP_PASS')) return smtp_send($to, $subj, $body, $replyTo, $html);
    $h = "From: StarAce <" . FANS . ">\r\nMIME-Version: 1.0";
    if ($html !== null) {
        $b = 'ace' . bin2hex(random_bytes(8));
        $h .= "\r\nContent-Type: multipart/alternative; boundary=\"$b\"";
        $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body))
              . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--";
    } else $h .= "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    if ($replyTo) $h .= "\r\nReply-To: " . $replyTo;
    return @mail($to, '=?UTF-8?B?' . base64_encode($subj) . '?=', $body, $h, '-f' . FANS);
}

// e-mail de boas-vindas que o jogador recebe ao se cadastrar
function welcome_mail($name, $lang) {
    // sem nome de Ace de verdade (o jogo manda "Você"/"You"/"Tú"/"Ace" de padrão), cumprimenta sem nome
    $noName = in_array(mb_strtolower(trim($name)), ['', 'você', 'voce', 'you', 'tú', 'tu', 'ace'], true);
    $n = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $L = [
      'pt' => ['subj' => $noName ? 'Bem-vindo à mesa! 🃏' : "Bem-vindo à mesa, $name! 🃏", 'hi' => $noName ? 'Bem-vindo à mesa!' : "Bem-vindo à mesa, $n!",
        'intro' => 'Agora você é oficialmente um Ace. Seu progresso está salvo nesta conta: dá pra jogar no celular ou no computador, é só entrar com este e-mail.',
        'tipsT' => 'Pra começar bem:',
        'tips' => ['🎸 Vença a banda pra subir de nível e destravar novos adversários', '🏁 Encare os desafios bônus pra ganhar StarPicks', '🤖 Chegue até o chefão REAL-X, o Arquiteto da Realidade', '🌍 Crie uma mesa online e chame seus amigos', '🏆 Dispute o ranking da semana'],
        'beta' => 'O jogo está em fase de testes e você está entre os primeiros a jogar. Achou um bug ou teve uma ideia? É só responder este e-mail, a gente lê tudo.',
        'btn' => 'Jogar agora', 'follow' => 'Siga a StarAce', 'app' => 'Baixe o app StarAce', 'bye' => 'Nos vemos na mesa!'],
      'en' => ['subj' => $noName ? 'Welcome to the table! 🃏' : "Welcome to the table, $name! 🃏", 'hi' => $noName ? 'Welcome to the table!' : "Welcome to the table, $n!",
        'intro' => "You're officially an Ace now. Your progress is saved to this account: play on your phone or computer, just sign in with this email.",
        'tipsT' => 'To get started:',
        'tips' => ['🎸 Beat the band to level up and unlock new opponents', '🏁 Take on the bonus challenges to earn StarPicks', '🤖 Make it to the boss REAL-X, the Architect of Reality', '🌍 Open an online table and invite your friends', '🏆 Climb the weekly leaderboard'],
        'beta' => "The game is in beta and you're one of the first to play. Found a bug or have an idea? Just reply to this email, we read everything.",
        'btn' => 'Play now', 'follow' => 'Follow StarAce', 'app' => 'Get the StarAce app', 'bye' => 'See you at the table!'],
      'es' => ['subj' => $noName ? '¡Bienvenido a la mesa! 🃏' : "¡Bienvenido a la mesa, $name! 🃏", 'hi' => $noName ? '¡Bienvenido a la mesa!' : "¡Bienvenido a la mesa, $n!",
        'intro' => 'Ahora eres oficialmente un Ace. Tu progreso está guardado en esta cuenta: juega en el celular o en la computadora, solo entra con este correo.',
        'tipsT' => 'Para empezar:',
        'tips' => ['🎸 Vence a la banda para subir de nivel y desbloquear nuevos rivales', '🏁 Juega los desafíos extra para ganar StarPicks', '🤖 Llega hasta el jefe REAL-X, el Arquitecto de la Realidad', '🌍 Crea una mesa online e invita a tus amigos', '🏆 Pelea por el ranking de la semana'],
        'beta' => 'El juego está en fase de pruebas y estás entre los primeros en jugar. ¿Encontraste un error o tienes una idea? Solo responde este correo, leemos todo.',
        'btn' => 'Jugar ahora', 'follow' => 'Sigue a StarAce', 'app' => 'Descarga la app StarAce', 'bye' => '¡Nos vemos en la mesa!'],
    ][$lang] ?? null;
    if (!$L) return null;
    $url = 'https://staraceband.com/game';
    $soc = ['Instagram' => 'https://www.instagram.com/staraceband', 'Spotify' => 'https://open.spotify.com/artist/2uhVrtDbQHZLrcrokN9Lon',
            'Apple Music' => 'https://music.apple.com/artist/starace/456832009', 'YouTube' => 'https://www.youtube.com/@staraceband'];
    $appUrl = 'https://api.myseat.com/app/starace';
    $text = $L['hi'] . "\n\n" . $L['intro'] . "\n\n" . $L['tipsT'] . "\n" . implode("\n", $L['tips']) . "\n\n" . $L['beta'] . "\n\n" . $L['btn'] . ": $url\n\n" . $L['bye'] . "\nStarAce\n\n— " . $L['follow'] . " —\n" . implode("\n", array_map(function ($k, $v) { return "$k: $v"; }, array_keys($soc), $soc)) . "\n" . $L['app'] . ": $appUrl\nhttps://staraceband.com\n";
    $li = ''; foreach ($L['tips'] as $t) $li .= '<tr><td style="padding:6px 0;font-size:15px;line-height:1.5;color:#fff3dc">' . htmlspecialchars($t, ENT_QUOTES, 'UTF-8') . '</td></tr>';
    $pl = ''; foreach ($soc as $k => $v) $pl .= '<a href="' . $v . '" style="display:inline-block;margin:4px;padding:9px 16px;border:1px solid #f5c94f;border-radius:999px;color:#f5c94f;text-decoration:none;font-size:14px;font-weight:bold">' . $k . '</a>';
    $esc = function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };
    $html = '<!doctype html><html><body style="margin:0;padding:0;background:#120306">'
      . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#120306"><tr><td align="center" style="padding:24px 12px">'
      . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#2b0b12;border-radius:18px;overflow:hidden;font-family:Arial,Helvetica,sans-serif">'
      . '<tr><td><a href="' . $url . '"><img src="' . $url . '/email/banner.jpg" width="600" alt="Ace of Stars Game" style="display:block;width:100%;height:auto;border:0"></a></td></tr>'
      . '<tr><td style="padding:28px 32px 8px"><h1 style="margin:0 0 14px;font-size:26px;line-height:1.2;color:#f5c94f">' . $L['hi'] . '</h1>'
      . '<p style="margin:0 0 20px;font-size:16px;line-height:1.55;color:#fff3dc">' . $esc($L['intro']) . '</p>'
      . '<p style="margin:0 0 6px;font-size:15px;font-weight:bold;color:#f5c94f">' . $esc($L['tipsT']) . '</p>'
      . '<table role="presentation" cellpadding="0" cellspacing="0">' . $li . '</table></td></tr>'
      . '<tr><td align="center" style="padding:24px 32px"><a href="' . $url . '" style="display:inline-block;background:#f5c94f;color:#2b0b12;font-weight:bold;font-size:18px;text-decoration:none;padding:15px 38px;border-radius:999px">' . $esc($L['btn']) . ' 🃏</a></td></tr>'
      . '<tr><td style="padding:0 32px 26px"><p style="margin:0;padding:16px 18px;background:rgba(0,0,0,.28);border-radius:12px;font-size:14px;line-height:1.55;color:#e8d8bf">' . $esc($L['beta']) . '</p></td></tr>'
      . '<tr><td style="padding:0 32px 30px;font-size:15px;color:#fff3dc">' . $esc($L['bye']) . '<br><b style="color:#f5c94f">StarAce</b></td></tr>'
      . '<tr><td align="center" style="padding:22px 24px 28px;border-top:1px solid rgba(245,201,79,.25);background:rgba(0,0,0,.18)">'
      . '<p style="margin:0 0 10px;font-size:13px;font-weight:bold;letter-spacing:2px;text-transform:uppercase;color:#f5c94f">' . $esc($L['follow']) . '</p>' . $pl
      . '<p style="margin:14px 0 0;font-size:14px;color:#e8d8bf">📱 <a href="' . $appUrl . '" style="color:#fff3dc;font-weight:bold">' . $esc($L['app']) . '</a> &nbsp;·&nbsp; 🌐 <a href="https://staraceband.com" style="color:#fff3dc;font-weight:bold">staraceband.com</a></p></td></tr>'
      . '</table></td></tr></table></body></html>';
    return [$L['subj'], $text, $html];
}

$lock = fopen($dir . '/.lock', 'c');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $id = clean_id($_GET['id'] ?? '');
    flock($lock, LOCK_EX);
    $R = jload($rankFile); $P = jload($playFile); norm($R, $P); gift_snap($R, $P, $playFile);
    flock($lock, LOCK_UN);
    out(full($R, $P, key_for($P, $id)));
}

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) out(['error' => 'bad request'], 400);
$id = clean_id($in['id'] ?? '');
if (strlen($id) < 8) out(['error' => 'bad request'], 400);
$a = $in['a'] ?? 'game';
$lang = in_array($in['lang'] ?? '', ['pt', 'en', 'es'], true) ? $in['lang'] : 'pt';

flock($lock, LOCK_EX);
$R = jload($rankFile); $P = jload($playFile); norm($R, $P);
gift_snap($R, $P, $playFile);
repair_once($R, $P, $rankFile, $playFile, 'jamd2', 'joaodonadi@gmail.com', ['JAMD']);
$key = key_for($P, $id);

if ($a === 'game') {
    $nailed = clamp($in['nailed'] ?? 0, 0, 80);
    $g = ['name' => clean_name($in['name'] ?? ''), 'av' => clean_av($in['av'] ?? ''), 'pts' => clamp($in['pts'] ?? 0, 0, 150),
          'win' => empty($in['win']) ? 0 : 1, 'nailed' => $nailed, 'hands' => clamp($in['hands'] ?? 0, $nailed, 80), 'mz' => clamp($in['mz'] ?? 0, 0, 10)];
    $prev = $R['all'][$key] ?? null;
    if ($prev && time() - ($prev['t'] ?? 0) < 15) { flock($lock, LOCK_UN); out(['error' => 'too fast'], 429); }
    $prevLevel = level_of($prev['pts'] ?? 0);
    $wk = week_key();
    if (!isset($R['weeks'][$wk])) $R['weeks'][$wk] = [];
    add_game($R['all'], $key, $g);
    if (isset($P['acc'][$key])) { $P['acc'][$key]['name'] = $g['name']; if ($g['av'] !== '') $P['acc'][$key]['av'] = $g['av']; }
    // bolas de cristal do Mystical Cat
    $lvNow = level_of($R['all'][$key]['pts']);
    [$catGot, $catFirst] = pow_after_game($P, 'cat', $key, $lvNow, CAT_LV, CAT_WINS, CAT_MAX, $g['win']);
    [$darkGot, $darkFirst] = pow_after_game($P, 'dark', $key, $lvNow, DARK_LV, DARK_WINS, DARK_MAX, $g['win']);
    // Right In The Middle: 1 de presente quando libera a Banda Especial (fora isso, só nos desafios bônus e na loja)
    $midGot = false; $midFirst = false;
    if (($R['all'][$key]['pts'] ?? 0) >= MID_SPECIAL_PTS) { $c = pow_of($P, 'mid', $key);
        if (empty($c['g'])) { $c['g'] = 1; if ($c['n'] < MID_MAX) { $c['n']++; $midGot = true; $midFirst = true; } $P['mid'][$key] = $c; } }
    // StarPicks da partida
    $picksGot = PICK_GAME + ($g['win'] ? PICK_WIN : 0) + min(PICK_NAIL_MAX, $g['nailed']) + ($lvNow > $prevLevel ? PICK_LEVEL * ($lvNow - $prevLevel) : 0);
    if (($P['pday'][$key] ?? '') !== day_key()) { $P['pday'][$key] = day_key(); $picksGot += PICK_DAY; }
    picks_add($P, $key, $picksGot);
    jsave($playFile, $P);
    add_game($R['weeks'][$wk], $key, $g);
    ksort($R['weeks']);
    $R['weeks'] = array_slice($R['weeks'], -8, null, true);
    jsave($rankFile, $R);
    flock($lock, LOCK_UN);
    out(full($R, $P, $key) + ['picksGot' => $picksGot, 'prevLevel' => $prevLevel, 'catGot' => $catGot, 'catFirst' => $catFirst, 'darkGot' => $darkGot, 'darkFirst' => $darkFirst, 'midGot' => $midGot, 'midFirst' => $midFirst]);
}

if ($a === 'profile') {
    if (isset($P['acc'][$key])) {
        $P['acc'][$key]['name'] = clean_name($in['name'] ?? '');
        $av = clean_av($in['av'] ?? ''); if ($av !== '') $P['acc'][$key]['av'] = $av;
        jsave($playFile, $P);
        // atualiza o nome e o personagem também no ranking
        $nm = $P['acc'][$key]['name'];
        if (isset($R['all'][$key])) { $R['all'][$key]['name'] = $nm; if ($av !== '') $R['all'][$key]['av'] = $av; }
        foreach ($R['weeks'] as $wk => $m) if (isset($m[$key])) { $R['weeks'][$wk][$key]['name'] = $nm; if ($av !== '') $R['weeks'][$wk][$key]['av'] = $av; }
        jsave($rankFile, $R);
    }
    flock($lock, LOCK_UN);
    out(['profile' => profile($R, $P, $key)]);
}

if ($a === 'gift') {
    $pr = profile($R, $P, $key); $n = gift_due($P, $key, !empty($pr['tester']));
    if ($n > 0) { picks_add($P, $key, $n); $P['gift'][$key] = $n; jsave($playFile, $P); }
    flock($lock, LOCK_UN);
    out(['gift' => $n, 'profile' => profile($R, $P, $key)]);
}

if ($a === 'buy') {
    $item = $in['item'] ?? ''; $pr = profile($R, $P, $key);
    if (!isset(SHOP[$item])) { flock($lock, LOCK_UN); out(['error' => 'item'], 400); }
    $tester = !empty($pr['tester']); $cap = ['beer' => DRINK_MAX, 'jack' => DRINK_MAX, 'cat' => CAT_MAX, 'mid' => MID_MAX, 'dark' => DARK_MAX][$item];
    if (!$tester && $pr[$item] >= $cap) { flock($lock, LOCK_UN); out(['error' => 'full', 'profile' => $pr], 409); }
    // conta de teste tem StarPicks e estoque infinitos
    if (!$tester && picks_of($P, $key) < SHOP[$item]) { flock($lock, LOCK_UN); out(['error' => 'picks', 'profile' => $pr], 409); }
    if (!$tester) picks_add($P, $key, -SHOP[$item]);
    if (!$tester) {
        if ($item === 'beer' || $item === 'jack') { $u = $P['inv'][$key] ?? ['b' => 0, 'j' => 0]; $f = $item === 'beer' ? 'b' : 'j'; $u[$f] = ($u[$f] ?? 0) - 1; $P['inv'][$key] = $u; }
        else { $c = pow_of($P, $item, $key); $c['n']++; $P[$item][$key] = $c; }
    }
    jsave($playFile, $P);
    flock($lock, LOCK_UN);
    out(['ok' => true, 'profile' => profile($R, $P, $key)]);
}

if ($a === 'use') {
    $pr = profile($R, $P, $key);
    if (in_array($in['item'] ?? '', ['cat', 'dark', 'mid'], true)) {
        $pw = $in['item'];
        if ($pr[$pw] < 1) { flock($lock, LOCK_UN); out(['error' => 'empty', 'profile' => $pr], 409); }
        if (empty($pr['tester'])) { $c = pow_of($P, $pw, $key); $c['n']--; $P[$pw][$key] = $c; jsave($playFile, $P); }
        flock($lock, LOCK_UN);
        out(['profile' => profile($R, $P, $key)]);
    }
    $item = ($in['item'] ?? '') === 'jack' ? 'j' : 'b';
    if (($item === 'j' ? $pr['jack'] : $pr['beer']) < 1) { flock($lock, LOCK_UN); out(['error' => 'empty', 'profile' => $pr], 409); }
    if (!empty($pr['tester'])) { flock($lock, LOCK_UN); out(['profile' => $pr]); }
    $u = $P['inv'][$key] ?? ['b' => 0, 'j' => 0];
    $u[$item] = ($u[$item] ?? 0) + 1;
    $P['inv'][$key] = $u;
    jsave($playFile, $P);
    flock($lock, LOCK_UN);
    out(['profile' => profile($R, $P, $key)]);
}

if ($a === 'discover') {
    $game = $in['game'] ?? '';
    if (isset(MINI_GAMES[$game])) { $d = $P['disc'][$key] ?? []; if (!in_array($game, $d, true)) { $d[] = $game; $P['disc'][$key] = $d; jsave($playFile, $P); } }
    flock($lock, LOCK_UN);
    out(['profile' => profile($R, $P, $key)]);
}

if ($a === 'ministart' || $a === 'minidone') {
    $game = $in['game'] ?? '';
    if (!isset(MINI_GAMES[$game])) { flock($lock, LOCK_UN); out(['error' => 'game'], 400); }
    $pr = profile($R, $P, $key); $tester = !empty($pr['tester']);
    $m = $P['mini'][$key][$game] ?? ['d' => '', 's' => 0, 'done' => 1];
    if ($a === 'ministart') {
        if (mini_free($P, $key)) $P['mini'][$key]['_free'] = day_key();
        elseif (empty($in['pay'])) { flock($lock, LOCK_UN); out(['error' => 'tried', 'profile' => $pr], 409); }
        elseif (!$tester && picks_of($P, $key) < MINI_COST) { flock($lock, LOCK_UN); out(['error' => 'picks', 'profile' => $pr], 409); }
        elseif (!$tester) picks_add($P, $key, -MINI_COST);
        $P['mini'][$key][$game] = ['d' => day_key(), 's' => time(), 'done' => 0];
        jsave($playFile, $P); flock($lock, LOCK_UN);
        out(['ok' => true, 'profile' => profile($R, $P, $key)]);
    }
    // minidone: só vale uma vez por largada, e a corrida precisa ter durado o mínimo
    if (!empty($m['done']) || time() - ($m['s'] ?? 0) < MINI_GAMES[$game]) { flock($lock, LOCK_UN); out(['error' => 'bad', 'profile' => $pr], 409); }
    $m['done'] = 1; $P['mini'][$key][$game] = $m;
    $prize = null; $picksGot = 0;
    if (!empty($in['win'])) {
        $picksGot = PICK_MINI; picks_add($P, $key, PICK_MINI);
        $room = $tester ? ['beer' => 1, 'jack' => 1, 'cat' => 1, 'mid' => 1, 'dark' => 1] : ['beer' => $pr['beer'] < DRINK_MAX, 'jack' => $pr['jack'] < DRINK_MAX, 'cat' => $pr['cat'] < CAT_MAX, 'mid' => $pr['mid'] < MID_MAX, 'dark' => $pr['dark'] < DARK_MAX];
        $pool = array_filter(MINI_PRIZES, function ($w, $k) use ($room) { return $room[$k]; }, ARRAY_FILTER_USE_BOTH);
        if ($pool) {
            $r = random_int(1, array_sum($pool));
            foreach ($pool as $k => $w) { $r -= $w; if ($r <= 0) { $prize = $k; break; } }
            if (!$tester) {
                if ($prize === 'beer' || $prize === 'jack') { $u = $P['inv'][$key] ?? ['b' => 0, 'j' => 0]; $f = $prize === 'beer' ? 'b' : 'j'; $u[$f] = ($u[$f] ?? 0) - 1; $P['inv'][$key] = $u; }
                else { $c = pow_of($P, $prize, $key); $c['n']++; $P[$prize][$key] = $c; }
            }
        } else $prize = 'full';
    }
    jsave($playFile, $P); flock($lock, LOCK_UN);
    out(['prize' => $prize, 'picksGot' => $picksGot, 'profile' => profile($R, $P, $key)]);
}

if ($a === 'code') {
    $email = strtolower(trim((string)($in['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) { flock($lock, LOCK_UN); out(['error' => 'email'], 400); }
    $h = sha1($email); $c = $P['codes'][$h] ?? ['sent' => []];
    $now = time();
    $c['sent'] = array_values(array_filter($c['sent'] ?? [], function ($t) use ($now) { return $now - $t < 3600; }));
    if ((count($c['sent']) && $now - end($c['sent']) < 45) || count($c['sent']) >= 6) { flock($lock, LOCK_UN); out(['error' => 'wait'], 429); }
    $code = (string)random_int(100000, 999999);
    $c = ['code' => $code, 'exp' => $now + 1800, 'tries' => 0, 'dev' => $id, 'sent' => array_merge($c['sent'], [$now])];
    $P['codes'][$h] = $c;
    // limpa códigos velhos
    foreach ($P['codes'] as $k => $v) if (($v['exp'] ?? 0) < $now - 86400) unset($P['codes'][$k]);
    jsave($playFile, $P);
    flock($lock, LOCK_UN);
    $T = [
        'pt' => ["Seu código do Ace of Stars: $code", "Olá!\n\nSeu código pra salvar o progresso no Ace of Stars Game é:\n\n    $code\n\nEle vale por 30 minutos. Se não foi você, é só ignorar este e-mail.\n\nStarAce\nhttps://staraceband.com/game\n"],
        'en' => ["Your Ace of Stars code: $code", "Hi!\n\nYour code to save your progress in Ace of Stars Game is:\n\n    $code\n\nIt’s valid for 30 minutes. If this wasn’t you, just ignore this email.\n\nStarAce\nhttps://staraceband.com/game\n"],
        'es' => ["Tu código de Ace of Stars: $code", "¡Hola!\n\nTu código para guardar tu progreso en Ace of Stars Game es:\n\n    $code\n\nVale por 30 minutos. Si no fuiste tú, ignora este correo.\n\nStarAce\nhttps://staraceband.com/game\n"],
    ][$lang];
    $ok = send_mail($email, $T[0], $T[1]);
    out($ok ? ['ok' => true] : ['error' => 'mail'], $ok ? 200 : 502);
}

if ($a === 'verify' || $a === 'link') {
    $email = strtolower(trim((string)($in['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) { flock($lock, LOCK_UN); out(['error' => 'email'], 400); }
    $h = sha1($email);
    if ($a === 'verify') {
        $c = $P['codes'][$h] ?? null;
        if (!$c || ($c['exp'] ?? 0) < time() || ($c['tries'] ?? 0) >= 5) { flock($lock, LOCK_UN); out(['error' => 'expired'], 400); }
        if (!hash_equals((string)$c['code'], preg_replace('/\D/', '', (string)($in['code'] ?? '')))) {
            $P['codes'][$h]['tries'] = ($c['tries'] ?? 0) + 1; jsave($playFile, $P); flock($lock, LOCK_UN); out(['error' => 'code'], 400);
        }
        unset($P['codes'][$h]);
    }
    $acctKey = 'u' . substr(sha1($email), 0, 16);
    $isNew = !isset($P['acc'][$acctKey]);
    $mode = $in['mode'] ?? '';
    $devName = clean_name($in['name'] ?? ''); $devAv = clean_av($in['av'] ?? '');
    // e-mail já tem outro personagem: pergunta antes de mexer em qualquer coisa
    if (!$isNew && $key !== $acctKey && $mode === '') {
        $acc0 = $P['acc'][$acctKey];
        if (($acc0['name'] ?? '') !== $devName || (!empty($acc0['av']) && $devAv !== '' && $acc0['av'] !== $devAv)) {
            flock($lock, LOCK_UN);
            out(['conflict' => true, 'acc' => ['name' => $acc0['name'] ?? '', 'av' => $acc0['av'] ?? '']]);
        }
    }
    // ficar com o personagem deste aparelho: só troca nome e visual, os pontos dos dois se juntam igual
    if (!$isNew && $mode === 'takeover' && $key !== $acctKey) {
        $P['acc'][$acctKey]['name'] = $devName;
        foreach ($R['weeks'] as $wk => $m) if (isset($m[$acctKey])) { $R['weeks'][$wk][$acctKey]['name'] = $devName; $R['weeks'][$wk][$acctKey]['t'] = time(); }
        if (isset($R['all'][$acctKey])) { $R['all'][$acctKey]['name'] = $devName; $R['all'][$acctKey]['t'] = time(); }
        if ($devAv !== '') $P['acc'][$acctKey]['av'] = $devAv; else unset($P['acc'][$acctKey]['av']);
    }
    // junta o progresso deste aparelho na conta
    // aparelho que já era de outra conta só troca de conta; não mistura as duas
    if ($key !== $acctKey && !isset($P['acc'][$key])) absorb($R, $P, $key, $acctKey);
    $P['links'][$id] = $acctKey;
    $src = ($in['src'] ?? '') === 'app' ? 'app' : 'site';
    $name = clean_name($in['name'] ?? '');
    $optin = !empty($in['optin']);
    $acc = $P['acc'][$acctKey] ?? ['email' => $email, 'created' => time(), 'src' => $src, 'lang' => $lang];
    $acc['optin'] = $optin || !empty($acc['optin']);
    if ($isNew || empty($acc['name'])) $acc['name'] = $name;
    $av = clean_av($in['av'] ?? '');
    if ($isNew || empty($acc['av'])) { if ($av !== '') $acc['av'] = $av; }
    $P['acc'][$acctKey] = $acc;
    jsave($rankFile, $R); jsave($playFile, $P);
    flock($lock, LOCK_UN);
    if ($isNew) {
        // responde o jogo primeiro, depois manda os e-mails sem deixar o jogador esperando
        $resp = json_encode(full($R, $P, $acctKey) + ['ok' => true, 'new' => true], JSON_UNESCAPED_UNICODE);
        http_response_code(200); header('Content-Length: ' . strlen($resp)); header('Connection: close'); echo $resp;
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); else { @ob_end_flush(); flush(); }
        ignore_user_abort(true);
        $W = welcome_mail($name, $lang);
        if ($W) send_mail($email, $W[0], $W[1], FANS, $W[2]);
        $via = $src === 'app' ? 'app StarAce' : 'site staraceband.com';
        $when = gmdate('d/m/Y H:i', time() - 3 * 3600);
        send_mail(FANS, "[ACE OF STARS GAME] Novo cadastro via " . ($src === 'app' ? 'APP' : 'SITE') . ": $name",
            "Novo jogador cadastrado pelo jogo Ace of Stars Game.\n\n" .
            "Origem: Ace of Stars Game (staraceband.com/game)\n" .
            "Jogou pelo: $via\n" .
            "Nome de Ace: $name\n" .
            "E-mail: $email\n" .
            "Aceita receber novidades: " . ($optin ? 'SIM' : 'não') . "\n" .
            "Idioma: $lang\n" .
            "Data: $when (Brasília)\n", $email);
        exit;
    }
    out(full($R, $P, $acctKey) + ['ok' => true, 'new' => $isNew]);
}

flock($lock, LOCK_UN);
out(['error' => 'bad request'], 400);
