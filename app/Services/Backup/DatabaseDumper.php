<?php

namespace App\Services\Backup;

/**
 * Dumps the database to a gzip file through a bash pipeline.
 *
 * stderr goes to its OWN temp file (never into the dump) so a failure can be
 * reported with mysqldump's real message, and pipefail makes a mysqldump
 * failure fail the whole pipeline instead of being masked by gzip's exit code.
 */
class DatabaseDumper
{
    /**
     * @param  array{host:string,port:string,user:string,password:string,database:string}  $db
     * @return array{ok:bool,error:string}
     */
    public function dump(string $outGz, array $db): array
    {
        $tmp = sys_get_temp_dir();
        $cnf = tempnam($tmp, 'mysqldump_');
        $err = tempnam($tmp, 'mysqldump_err_');

        $ca  = (string) config('backup.ssl_ca');
        $tls = is_file($ca) && filesize($ca) > 0
            ? "ssl-ca={$ca}\nssl-verify-server-cert\n"
            : (app()->environment('production') ? null : "skip_ssl\n"); // plaintext only outside production (local dev DB)
        if ($tls === null) {
            @unlink($cnf);
            @unlink($err);

            return ['ok' => false, 'error' => "TLS CA bundle not found at {$ca} — refusing to dump over an unverified connection"];
        }

        file_put_contents($cnf, "[client]\npassword=\"" . str_replace(['\\', '"'], ['\\\\', '\\"'], $db['password']) . "\"\n" . $tls);
        chmod($cnf, 0600);

        // umask 077: the dump holds the entire database — the output file must be owner-only from creation.
        $script = 'umask 077; "$BK_BIN" --defaults-extra-file="$BK_CNF" --single-transaction --quick'
            . ' -h "$BK_HOST" -P "$BK_PORT" -u "$BK_USER" "$BK_DB" 2>"$BK_ERR" | gzip -c > "$BK_OUT"';

        $env = [
            'BK_BIN'  => config('backup.mysqldump_bin', 'mysqldump'),
            'BK_CNF'  => $cnf,
            'BK_HOST' => $db['host'],
            'BK_PORT' => $db['port'],
            'BK_USER' => $db['user'],
            'BK_DB'   => $db['database'],
            'BK_ERR'  => $err,
            'BK_OUT'  => $outGz,
        ];
        $prefix = '';
        foreach ($env as $k => $v) {
            $prefix .= $k . '=' . escapeshellarg((string) $v) . ' ';
        }

        try {
            exec($prefix . 'bash -o pipefail -c ' . escapeshellarg($script) . ' 2>&1', $shellOut, $rc);
            $stderr = trim((string) @file_get_contents($err));
        } finally {
            @unlink($cnf);
            @unlink($err);
        }

        if ($rc === 0) {
            return ['ok' => true, 'error' => ''];
        }

        $message = $stderr !== '' ? $stderr : trim(implode(' ', $shellOut));
        if ($message === '') {
            $message = 'mysqldump produced no error output';
        }

        return ['ok' => false, 'error' => "exit {$rc}: " . mb_substr($message, -2000)];
    }
}
