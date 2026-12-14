#!/usr/bin/perl

use strict;
use warnings;
use FCGI;
use DBI;
use DBD::SQLite;
use Math::BigInt;
use FindBin qw($RealBin);
use lib "$RealBin/../lib";

use TRUview::ScriptDecoder qw(
    decode_script
    decode_p2pkh_address
);

my $DB = $ENV{TRUVIEW_DB} // die "TRUVIEW_DB environment variable is not set";

my $dbh = DBI->connect(
    "dbi:SQLite:dbname=$DB", '', '',
    {
        RaiseError => 1,
        PrintError => 0,
        AutoCommit => 1,
        sqlite_open_flags => DBD::SQLite::OPEN_READONLY,
    }
) or die "Database connection failed";

$dbh->sqlite_busy_timeout(5000);

my $request = FCGI::Request();

while ($request->Accept() >= 0) {
    eval {
        my %p = query_params();

        print "Content-Type: text/html; charset=utf-8\r\n";
        print "Cache-Control: no-store\r\n\r\n";

        page_start();

        my $page = $p{page} // 'home';

        if ($page eq 'blocks') {
            show_blocks($p{p});
        }
        elsif ($page eq 'block') {
            show_block($p{height});
        }
        elsif ($page eq 'tx') {
            show_transaction($p{id});
        }
        elsif ($page eq 'address') {
            show_address($p{address});
        }
        elsif ($page eq 'search') {
            search($p{q});
        }
        else {
            show_home();
        }

        page_end();
    };

    if ($@) {
        my $error = "$@";
        $error =~ s/\s+/ /g;
        warn "TRUview request error: $error";

        print "Status: 500 Internal Server Error\r\n";
        print "Content-Type: text/plain; charset=utf-8\r\n\r\n";
        print "TRUview encountered an internal error.\n";
    }
}

$dbh->disconnect;

sub query_params {
    my %params;

    my $query = $ENV{QUERY_STRING} // '';

    for my $pair (split /&/, $query) {
        my ($key, $value) = split /=/, $pair, 2;

        $key //= '';
        $value //= '';

        for ($key, $value) {
            tr/+/ /;
            s/%([0-9a-fA-F]{2})/chr(hex($1))/eg;
        }

        $params{$key} = $value
            if $key =~ /\A[a-zA-Z0-9_]+\z/;
    }

    return %params;
}

sub esc {
    my ($v) = @_;
    $v //= '';
    $v =~ s/&/&amp;/g;
    $v =~ s/</&lt;/g;
    $v =~ s/>/&gt;/g;
    $v =~ s/"/&quot;/g;
    $v =~ s/'/&#39;/g;
    return $v;
}

sub url_encode {
    my ($v) = @_;
    $v //= '';
    $v =~ s/([^A-Za-z0-9_.~-])/sprintf("%%%02X", ord($1))/eg;
    return $v;
}

sub fmt {
    my ($n) = @_;
    $n = 0 unless defined $n;
    1 while $n =~ s/^(-?\d+)(\d{3})/$1,$2/;
    return $n;
}

sub amount {
    my ($atoms) = @_;
    $atoms //= '0';

    return 'Invalid amount'
        unless $atoms =~ /\A\d+\z/;

    $atoms = ('0' x (9 - length($atoms))) . $atoms
        if length($atoms) < 9;

    my $whole = substr($atoms, 0, -8);
    my $frac  = substr($atoms, -8);

    $whole =~ s/^0+(?=\d)//;

    $frac =~ s/0+$//;

    return $frac eq ''
        ? "$whole TRU"
        : "$whole.$frac TRU";
}

sub short_hash {
    my ($h) = @_;
    return '' unless defined $h;
    return length($h) > 24
        ? substr($h, 0, 12) . '...' . substr($h, -8)
        : $h;
}

sub link_block {
    my ($height, $label) = @_;
    return '<a href="/?page=block&amp;height='
        . esc($height) . '">'
        . esc(defined($label) ? $label : $height)
        . '</a>';
}

sub link_tx {
    my ($id, $label) = @_;
    return '<a class="hash" href="/?page=tx&amp;id='
        . esc($id) . '">'
        . esc(defined($label) ? $label : short_hash($id))
        . '</a>';
}

sub link_address {
    my ($address) = @_;
    return '<a href="/?page=address&amp;address='
        . esc($address) . '">'
        . esc($address)
        . '</a>';
}

sub page_start {
    print <<'HTML';
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>TRUview - TRU Blockchain Explorer</title>
<style>
* { box-sizing:border-box }
body {
    margin:0;
    background:#10151d;
    color:#e6edf3;
    font-family:system-ui,sans-serif;
}
header {
    background:#171f2b;
    border-bottom:1px solid #303b4b;
    padding:20px 5%;
}
.top {
    max-width:1250px;
    margin:auto;
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:20px;
    flex-wrap:wrap;
}
h1 { margin:0; font-size:27px; color:#a3e635 }
header p { margin:3px 0 0;color:#9ba9bb }
nav { display:flex;gap:18px;flex-wrap:wrap }
a { color:#a3e635;text-decoration:none }
a:hover { text-decoration:underline;color:#d9f99d }
main { max-width:1250px;margin:30px auto;padding:0 20px }
form { display:flex;gap:8px;margin-top:20px }
input {
    flex:1;min-width:0;background:#10151d;
    border:1px solid #435167;border-radius:6px;
    color:#fff;padding:12px;font-size:15px;
}
button {
    background:#84cc16;color:#10151d;border:0;
    padding:12px 20px;border-radius:6px;
    font-weight:700;cursor:pointer;
}
.stats {
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(160px,1fr));
    gap:14px;
}
.stat,section {
    background:#1b2634;border:1px solid #303b4b;
    border-radius:9px;overflow:hidden;
}
.stat { padding:18px }
.stat span { color:#9ba9bb;font-size:13px }
.stat strong { display:block;font-size:25px;margin-top:7px }
section { margin-top:25px }
h2 { margin:0;padding:17px 20px;font-size:18px }
table { width:100%;border-collapse:collapse }
th,td {
    text-align:left;padding:12px 15px;
    border-top:1px solid #303b4b;
    vertical-align:top;
}
th { color:#9ba9bb;font-size:12px }
td { font-size:14px }
.hash { font-family:monospace;overflow-wrap:anywhere;color:#78b8ff }
.mono { font-family:monospace;overflow-wrap:anywhere }
.muted { color:#9ba9bb }
.content { padding:18px 20px }
.row {
    display:grid;grid-template-columns:190px 1fr;
    gap:15px;padding:12px 0;
    border-bottom:1px solid #303b4b;
}
.row:last-child { border:0 }
.label { color:#9ba9bb }
.pager { display:flex;justify-content:space-between;padding:18px }
.pill {
    display:inline-block;background:#293849;
    padding:4px 9px;border-radius:5px;
    font-size:12px;
}
.script {
    background:#10151d;padding:12px;
    border-radius:6px;overflow-wrap:anywhere;
    font-size:12px;margin-top:8px;
}
footer { color:#8391a3;padding:30px;text-align:center }
.empty { padding:25px;color:#9ba9bb }
@media(max-width:650px) {
    .row { grid-template-columns:1fr;gap:5px }
    th:nth-child(2),td:nth-child(2) { display:none }
    form { flex-wrap:wrap }
    button { width:100% }
}
</style>
</head>
<body>
<header>
<div class="top">
<div>
<h1>TRUview</h1>
<p>TRU Blockchain Explorer</p>
</div>
<nav>
<a href="/">Dashboard</a>
<a href="/?page=blocks">Blocks</a>
</nav>
</div>
</header>
<main>
<form action="/" method="get">
<input type="hidden" name="page" value="search">
<input name="q" placeholder="Search block height, block hash, transaction ID, or TRU address">
<button type="submit">Search</button>
</form>
HTML
}

sub page_end {
    print <<'HTML';
</main>
<footer>TRUview · Powered by the Truelectrum index</footer>
</body>
</html>
HTML
}

sub show_home {
    my ($height) = $dbh->selectrow_array(
        "SELECT MAX(height) FROM blocks"
    );

    my @stats = (
        ['Indexed Height', fmt($height)],
        ['Blocks', fmt(scalar $dbh->selectrow_array(
            "SELECT COUNT(*) FROM blocks"))],
        ['Transactions', fmt(scalar $dbh->selectrow_array(
            "SELECT COUNT(*) FROM transactions"))],
        ['Inputs', fmt(scalar $dbh->selectrow_array(
            "SELECT COUNT(*) FROM inputs"))],
        ['Outputs', fmt(scalar $dbh->selectrow_array(
            "SELECT COUNT(*) FROM outputs"))],
    );

    print '<div class="stats">';

    for my $s (@stats) {
        print '<div class="stat"><span>', esc($s->[0]),
              '</span><strong>', esc($s->[1]), '</strong></div>';
    }

    print '</div>';

    my $rows = $dbh->selectall_arrayref(
        "SELECT height,hash,timestamp,format
         FROM blocks ORDER BY height DESC LIMIT 15",
        { Slice => {} }
    );

    print '<section><h2>Latest Blocks</h2>';
    print '<table><tr><th>Height</th><th>Block Hash</th><th>Time</th></tr>';

    for my $r (@$rows) {
        print '<tr><td>', link_block($r->{height}),
              '</td><td class="hash">', esc(short_hash($r->{hash})),
              '</td><td>', esc(scalar localtime($r->{timestamp})),
              '</td></tr>';
    }

    print '</table></section>';

    my $txs = $dbh->selectall_arrayref(
        "SELECT txid,block_height,tx_position,coinbase
         FROM transactions
         ORDER BY block_height DESC,tx_position DESC LIMIT 10",
        { Slice => {} }
    );

    print '<section><h2>Latest Transactions</h2>';
    print '<table><tr><th>Transaction ID</th><th>Block</th><th>Type</th></tr>';

    for my $t (@$txs) {
        print '<tr><td>', link_tx($t->{txid}),
              '</td><td>', link_block($t->{block_height}),
              '</td><td>', $t->{coinbase}
                    ? '<span class="pill">Coinbase</span>'
                    : 'Regular',
              '</td></tr>';
    }

    print '</table></section>';
}

sub show_blocks {
    my ($p) = @_;

    $p = 1 unless defined($p) && $p =~ /\A\d+\z/ && $p > 0;
    $p = 1 if $p > 1000000;

    my $limit = 50;
    my $offset = ($p - 1) * $limit;

    my ($total) = $dbh->selectrow_array(
        "SELECT COUNT(*) FROM blocks"
    );

    my $rows = $dbh->selectall_arrayref(
        "SELECT b.height,b.hash,b.timestamp,b.format,
                COUNT(t.txid) AS tx_count
         FROM blocks b
         LEFT JOIN transactions t ON t.block_height=b.height
         GROUP BY b.height
         ORDER BY b.height DESC
         LIMIT ? OFFSET ?",
        { Slice => {} }, $limit, $offset
    );

    print '<section><h2>Blocks</h2>';
    print '<table><tr><th>Height</th><th>Hash</th><th>Transactions</th><th>Time</th></tr>';

    for my $r (@$rows) {
        print '<tr><td>', link_block($r->{height}),
              '</td><td class="hash">', esc(short_hash($r->{hash})),
              '</td><td>', fmt($r->{tx_count}),
              '</td><td>', esc(scalar localtime($r->{timestamp})),
              '</td></tr>';
    }

    print '</table><div class="pager">';

    if ($p > 1) {
        print '<a href="/?page=blocks&amp;p=', $p-1,
              '">← Newer</a>';
    } else {
        print '<span></span>';
    }

    print '<span class="muted">Page ', $p,
          ' · ', fmt($total), ' blocks</span>';

    if ($offset + $limit < $total) {
        print '<a href="/?page=blocks&amp;p=', $p+1,
              '">Older →</a>';
    }

    print '</div></section>';
}

sub show_block {
    my ($height) = @_;

    unless (defined($height) && $height =~ /\A\d+\z/) {
        return message('Invalid block height.');
    }

    my $b = $dbh->selectrow_hashref(
        "SELECT * FROM blocks WHERE height=?", undef, $height
    );

    return message('Block not found.') unless $b;

    print '<section><h2>Block ', fmt($b->{height}), '</h2><div class="content">';

    detail('Height', fmt($b->{height}));
    detail('Hash', '<span class="mono">' . esc($b->{hash}) . '</span>');
    detail('Previous Block', link_block(
        $b->{height}-1, short_hash($b->{previous_hash})));
    detail('Timestamp', esc(scalar localtime($b->{timestamp})));
    detail('Format', '<span class="pill">' . esc($b->{format}) . '</span>');
    detail('Metadata', '<span class="mono">' . esc($b->{metadata_json}) . '</span>');

    my $txs = $dbh->selectall_arrayref(
        "SELECT txid,tx_position,coinbase
         FROM transactions
         WHERE block_height=?
         ORDER BY tx_position",
        { Slice => {} }, $height
    );

    print '</div></section>';
    print '<section><h2>Transactions (', scalar(@$txs), ')</h2>';

    if (@$txs) {
        print '<table><tr><th>Position</th><th>Transaction</th><th>Type</th></tr>';

        for my $t (@$txs) {
            print '<tr><td>', $t->{tx_position},
                  '</td><td>', link_tx($t->{txid}),
                  '</td><td>', $t->{coinbase} ? 'Coinbase' : 'Regular',
                  '</td></tr>';
        }

        print '</table>';
    } else {
        print '<div class="empty">No indexed transactions.</div>';
    }

    print '</section>';
}

sub show_transaction {
    my ($id) = @_;

    unless (defined($id) && $id =~ /\A[0-9a-fA-F]{64}\z/) {
        return message('Invalid transaction ID.');
    }

    my $t = $dbh->selectrow_hashref(
        "SELECT * FROM transactions WHERE txid=?",
        undef, lc($id)
    );

    return message('Transaction not found.') unless $t;

    print '<section><h2>Transaction</h2><div class="content">';

    detail('Transaction ID',
        '<span class="mono">' . esc($t->{txid}) . '</span>');
    detail('Block', link_block($t->{block_height}));
    detail('Position', $t->{tx_position});
    detail('Type', $t->{coinbase} ? 'Coinbase' : 'Regular');
    detail('Version', $t->{version});
    detail('Lock Time', $t->{lock_time});
    detail('Metadata', '<span class="mono">' .
        esc($t->{metadata_json}) . '</span>');

    print '</div></section>';

    my $inputs = $dbh->selectall_arrayref(
        "SELECT i.*,o.amount_atoms,o.script_pubkey
         FROM inputs i
         LEFT JOIN outputs o
           ON o.txid=i.previous_txid
          AND o.output_index=i.previous_vout
         WHERE i.txid=?
         ORDER BY i.input_index",
        { Slice => {} }, $t->{txid}
    );

    print '<section><h2>Inputs (', scalar(@$inputs), ')</h2>';

    if (@$inputs) {
        print '<table><tr><th>Index</th><th>Previous Output</th><th>Amount</th></tr>';

        for my $i (@$inputs) {
            print '<tr><td>', $i->{input_index},
                  '</td><td>', link_tx($i->{previous_txid}),
                  ' : ', $i->{previous_vout},
                  '</td><td>', defined($i->{amount_atoms})
                    ? esc(amount($i->{amount_atoms}))
                    : '<span class="muted">Not found</span>',
                  '</td></tr>';
        }

        print '</table>';
    } else {
        print '<div class="empty">No indexed inputs (coinbase transactions have no previous inputs).</div>';
    }

    print '</section>';

    my $outputs = $dbh->selectall_arrayref(
        "SELECT * FROM outputs
         WHERE txid=? ORDER BY output_index",
        { Slice => {} }, $t->{txid}
    );

    print '<section><h2>Outputs (', scalar(@$outputs), ')</h2>';

    if (@$outputs) {
        print '<table><tr><th>Index</th><th>Amount</th><th>Destination / Script</th></tr>';

        for my $o (@$outputs) {
            my $decoded = decode_script($o->{script_pubkey});

            my $destination;

            if ($decoded->{type} eq 'P2PKH') {
                $destination = link_address($decoded->{address});
            } else {
                $destination = '<span class="pill">' .
                    esc($decoded->{type}) . '</span>';
            }

            print '<tr><td>', $o->{output_index},
                  '</td><td>', esc(amount($o->{amount_atoms})),
                  '</td><td>', $destination,
                  '<div class="script">', esc($o->{script_pubkey}),
                  '</div></td></tr>';
        }

        print '</table>';
    } else {
        print '<div class="empty">No indexed outputs.</div>';
    }

    print '</section>';
}

sub show_address {
    my ($address) = @_;

    return message('Invalid address.')
        unless defined($address) && length($address) <= 100;

    my $decoded = decode_p2pkh_address($address);

    return message('Invalid TRU mainnet P2PKH address.')
        unless $decoded;

    my $script = '76a914' . $decoded->{hash160} . '88ac';

    # Deliberately uses the existing database without adding an index.
    my $rows = $dbh->selectall_arrayref(
        "SELECT o.txid,o.output_index,o.amount_atoms,
                o.creation_height,
                EXISTS (
                    SELECT 1 FROM inputs i
                    WHERE i.previous_txid=o.txid
                      AND i.previous_vout=o.output_index
                ) AS spent
         FROM outputs o
         WHERE o.script_pubkey=?
         ORDER BY o.creation_height DESC,o.txid
         LIMIT 100",
        { Slice => {} }, $script
    );

    # Exact balance calculation without floating-point arithmetic.
    my $balance = Math::BigInt->new(0);
    my $received = Math::BigInt->new(0);
    my $spent_count = 0;

    my $all = $dbh->selectall_arrayref(
        "SELECT o.amount_atoms,
                EXISTS (
                    SELECT 1 FROM inputs i
                    WHERE i.previous_txid=o.txid
                      AND i.previous_vout=o.output_index
                ) AS spent
         FROM outputs o WHERE o.script_pubkey=?",
        { Slice => {} }, $script
    );

    for my $o (@$all) {
        next unless $o->{amount_atoms} =~ /\A\d+\z/;

        $received->badd($o->{amount_atoms});

        if ($o->{spent}) {
            $spent_count++;
        } else {
            $balance->badd($o->{amount_atoms});
        }
    }

    print '<section><h2>Address</h2><div class="content">';

    detail('Address', '<span class="mono">' . esc($address) . '</span>');
    detail('Balance', esc(amount($balance->bstr)));
    detail('Total Received', esc(amount($received->bstr)));
    detail('Received Outputs', scalar(@$all));
    detail('Spent Outputs', $spent_count);

    print '</div></section>';
    print '<section><h2>Latest Received Outputs</h2>';

    if (@$rows) {
        print '<table><tr><th>Transaction</th><th>Output</th><th>Amount</th><th>Block</th><th>Status</th></tr>';

        for my $r (@$rows) {
            print '<tr><td>', link_tx($r->{txid}),
                  '</td><td>', $r->{output_index},
                  '</td><td>', esc(amount($r->{amount_atoms})),
                  '</td><td>', link_block($r->{creation_height}),
                  '</td><td>', $r->{spent}
                    ? 'Spent' : '<span class="pill">Unspent</span>',
                  '</td></tr>';
        }

        print '</table>';
    } else {
        print '<div class="empty">No outputs found for this address.</div>';
    }

    print '</section>';
}

sub search {
    my ($q) = @_;

    $q //= '';
    $q =~ s/^\s+|\s+$//g;

    return message('Enter a search value.')
        unless length($q);

    if ($q =~ /\A\d+\z/) {
        my ($exists) = $dbh->selectrow_array(
            "SELECT 1 FROM blocks WHERE height=?", undef, $q
        );

        return show_block($q) if $exists;
    }

    if ($q =~ /\A[0-9a-fA-F]{64}\z/) {
        my ($block) = $dbh->selectrow_array(
            "SELECT height FROM blocks WHERE hash=?",
            undef, lc($q)
        );

        return show_block($block) if defined $block;

        my ($tx) = $dbh->selectrow_array(
            "SELECT txid FROM transactions WHERE txid=?",
            undef, lc($q)
        );

        return show_transaction($tx) if defined $tx;
    }

    if ($q =~ /\A[1-9A-HJ-NP-Za-km-z]{26,40}\z/) {
        my $decoded = decode_p2pkh_address($q);
        return show_address($q) if $decoded;
    }

    message('No matching block, transaction, or valid TRU address was found.');
}

sub detail {
    my ($label, $value) = @_;
    print '<div class="row"><div class="label">', esc($label),
          '</div><div>', $value, '</div></div>';
}

sub message {
    my ($text) = @_;
    print '<section><h2>TRUview</h2><div class="empty">',
          esc($text), '</div></section>';
}

1;
