<?php

/*
| Server backups (docs/BACKUPS.md): every night at 02:00 Lagos time, every database the cPanel account owns is dumped,
| encrypted with the owner's public key and uploaded to praxisjbs@gmail.com's Drive; every Sunday at 03:00, each
| site's uploaded files too. Nothing here is a secret: the read-only MySQL user's password lives only in
| ~/.backup-my.cnf on the server (backups:setup writes it), and the private key only on the owner's PC.
*/

$home = env('BACKUP_HOME', dirname(base_path()));

return [

    // The cPanel account's home (/home/smartqaq on live: praxis_core's parent) and where backups wait on the server.
    // Never under public_html; backups:setup makes it 700.
    'home' => $home,
    'dir' => env('BACKUP_DIR', $home . '/backups'),

    // The read-only MySQL user backups:setup creates through uapi, and the client file holding its password (600)
    'cpanel_user' => env('BACKUP_CPANEL_USER', 'smartqaq'),
    'mysql_user' => env('BACKUP_MYSQL_USER', 'smartqaq_bkread'),
    'mysql_cnf' => env('BACKUP_MYSQL_CNF', $home . '/.backup-my.cnf'),
    'mysql_host' => env('BACKUP_MYSQL_HOST', 'localhost'),
    'mysql_port' => env('BACKUP_MYSQL_PORT'),

    // Where the list of databases comes from: 'cpanel' (uapi Mysql list_databases: every database the account owns,
    // so a new one is backed up without anyone remembering) or 'mysql' (SHOW DATABASES starting with the prefix:
    // local runs and tests, where there is no cPanel)
    'databases_from' => env('BACKUP_DATABASES_FROM', 'cpanel'),
    'database_prefix' => env('BACKUP_DATABASE_PREFIX', 'smartqaq_'),

    // The weekly restore test imports each fresh dump here, compares it, then empties it (created by backups:setup).
    // It is never backed up itself.
    'scratch_database' => env('BACKUP_SCRATCH_DATABASE', 'smartqaq_bkrestore'),
    'exclude_databases' => array_values(array_filter(explode(',', (string) env('BACKUP_EXCLUDE_DATABASES', '')))),
    'restore_test_day' => 'sunday',

    // Programs (cPanel's PATH has them; Laragon's on a Windows PC)
    'bin' => [
        'mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
        'mysql' => env('BACKUP_MYSQL', 'mysql'),
        'tar' => env('BACKUP_TAR', 'tar'),
        'uapi' => env('BACKUP_UAPI', 'uapi'),
    ],

    /*
    | The five sites, as found on the server on 4 Nov 2026 (the account owned exactly these five databases). A database
    | belongs to the first site with a matching name (* is a wildcard); a database no site claims is still backed up,
    | under other/<database>, and rings the owner so it can be added here. 'files' are folders under the home, tarred
    | every Sunday without the 'exclude' names (any folder or file of that name, at any depth).
    */
    'sites' => [
        'praxis' => [
            'label' => 'HQ, jbspraxis.com and the portal',
            'databases' => ['smartqaq_praxis_core'],
            // public_html/PRAXIS/storage is not listed: it is storage:link's symlink to praxis_core/storage/app/public
            'files' => ['praxis_core/storage/app/private', 'praxis_core/storage/app/public', 'praxis_site/storage/app'],
        ],
        'lpc' => [
            'label' => 'bureau.lpc.cm and lpc.cm',
            'databases' => ['smartqaq_lpc_core'],
            'files' => ['public_html/bureau.lpc.cm/uploads', 'public_html/lpc.cm/uploads'],
        ],
        'nfelia' => [
            'label' => 'nfelia.com (nfelia.lpc.cm redirects there)',
            'databases' => ['smartqaq_nfelia_core'],
            // storage/ holds the private records, order proofs, signatures and MoMo receipts; its pdf/ only caches.
            // nfelia.lpc.cm was retired on 11 Nov 2026: its folder holds only a redirect to nfelia.com (the old app copy
            // is archived privately in ~/old_sites), so it has no upload folders left to back up.
            'files' => ['public_html/nfelia.com/uploads', 'public_html/nfelia.com/storage'],
            'exclude' => ['framework', 'release', 'tmp'],
        ],
        // HOD Lekki moved from hodlc.lpc.cm to its own domain on 11 Nov 2026: the app now lives in
        // public_html/hodlekki (public_html/hodlc.lpc.cm holds only a redirect). The key stays `hodlc` so
        // the Drive folders and file names carry on.
        'hodlc' => [
            'label' => 'hodlekki.org (was hodlc.lpc.cm)',
            'databases' => ['smartqaq_hodlc'],
            'files' => ['public_html/hodlekki/uploads', 'public_html/hodlekki/assets/uploads'],
        ],
        'smartls' => [
            'label' => 'smartls.cm (the account’s main domain)',
            'databases' => ['smartqaq_smartls'],
            // The docroot is public_html itself: only its upload folders, never the rest (other sites, old archives).
            // www/uploads is the same folder as public_html/uploads (www is a link to public_html).
            'files' => ['public_html/uploads', 'public_html/administration/uploads', 'public_html/administration/upload',
                'public_html/administration/storage', 'public_html/assets/uploads', 'uploads'],
        ],
    ],

    // Left out of every files backup: caches, logs, sessions and installed packages, and archives and old copies
    // (the old .zip and .tar exports and the .bak, .failed_, .pre_ and _backup_ copies on the server are not uploads)
    'exclude' => ['cache', 'sessions', 'logs', 'vendor', 'node_modules', '*.log', 'error_log',
        '*.zip', '*.tar', '*.tar.gz', '*.tgz', '*.bak', '*.failed_*', '*.pre_*', '*_backup_*'],

    // How many of each Drive keeps (dates, newest first), and how many the server keeps in the backups folder
    'retention' => ['daily' => 30, 'monthly' => 12, 'files' => 8],
    'local_keep' => ['db' => 7, 'files' => 2],

    // A site whose last good database backup is older than this rings the owner (hourly check)
    'stale_hours' => 26,
    'files_stale_days' => 8,

    'drive' => [
        'root' => 'JBS Praxis – Server backups',
        'readme' => 'READ ME FIRST – how to restore.pdf',
        // System health › Google Drive space: amber from the first, red from the second (owner's decision, 22 Dec 2026)
        'warn_percent' => 80,
        'bad_percent' => 95,
        // Resumable upload chunk: a multiple of 256 KiB, as Drive requires. Under 2 MB: PHP puts a larger request body
        // in a temporary file, so the whole backup would be written to the disk once more on its way out.
        'chunk_bytes' => (int) env('BACKUP_DRIVE_CHUNK', 1024 * 1024),
    ],

    // An upload that failed is sent again by backups:check, hourly, from the encrypted file still on the server: files
    // of the last `days` days, each at most `tries` times (a full Drive doesn't use one up), and no new file is
    // started once a run has taken `minutes` minutes
    'retry' => ['days' => 7, 'tries' => 24, 'minutes' => 20],

    // The most disk the weekly files backup uses, in KB a second, reading and writing together. The cPanel plan allows
    // 1 MB a second for the whole account, so about a third: the sites' visitors keep the rest. 0: no limit.
    'files_disk_kb' => 350,

    // The owner's public key (PEM). The private half never leaves the owner's PC (deploy/backups/pc/New-BackupKey.ps1).
    'public_key' => env('BACKUP_PUBLIC_KEY_FILE', resource_path('backups/owner-public-key.pem')),
];
