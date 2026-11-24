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

        file_put_contents($cnf, "[client]\npassword=\"" . str_replace(['\\', '"'], ['\\\\', '\\"'], $db['password']) . "\"\nskip_ssl\n");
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
