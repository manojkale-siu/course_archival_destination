# Course Migrator Destination

The receiver accepts two transports at `/local/coursemigrator/receive.php`. Existing Origins can continue to POST the multipart `mbz` and `metadata` fields with their current receiver token. SFTP-enabled Origins upload the backup to the server's SSH/SFTP service and POST only the metadata.

## Configure authentication for older Origins

Before upgrading, retrieve the current shared token from the previous working Destination deployment or one of the older Origins. After the Moodle upgrade, open **Site administration → Plugins → Local plugins → Course Migrator Receiver** and save it under **Legacy Origin authentication token**. Moodle stores the token encrypted. Older Origins can keep their current configuration when the token matches. The legacy receiver returns HTTP 503 until the setting is populated. The per-Origin SFTP tokens below also authenticate the status endpoint.

## Enable SFTP for a pilot Origin

After upgrading, open **Plugins overview → Course Migrator Receiver → Settings** and enter the Origin mapping in **SFTP Origins**. The key is the exact Origin Moodle base URL without a trailing slash. Set the same token in the Origin plugin settings. Keep tokens out of Git and use a distinct token and inbox for each Origin.

```json
{"https://origin.example.edu":{"token":"ENTER_TOKEN","directory":"/data/temp"}}
```

The settings page encrypts the saved mapping. Sites with an existing server-side mapping can keep it as a fallback. The setting overrides config.php for the same Origin URL. The legacy layout is:

```php
$CFG->local_coursemigrator_sftp_origins = [
    'https://origin.example.edu' => [
        'token' => getenv('COURSEMIGRATOR_PILOT_TOKEN'),
        'directory' => '/data/temp',
    ],
];
```

Use the **Destination filesystem path** here. The path visible to the SFTP account may differ if it is chrooted. The Origin SFTP account must be able to upload and rename files in its inbox. The Destination PHP worker needs to read those files and write to Moodle's temporary storage and the existing archive directory. Keep inboxes outside the web root and isolate the accounts from each other. The receiver does not need phpseclib because SSH handles inbound file transfers.

The settings page also controls archive paths and permissions, the transfer lock wait, report and CSV options, category visibility, and backup and restore options. The receiver and manual restore use the same primary archive path. Manual restore can also look in the previous archive directory.

## Transfer and verification

1. Origin uploads `<id>.part` with SFTP and renames it to `<id>.mbz` after checking the byte count.
2. Origin sends an authenticated HTTPS form POST with JSON in the `metadata` field. The `transfer` object contains the `sftp` protocol, the 32-character lowercase hexadecimal ID, the byte size, and the lowercase SHA-256 digest.
3. Destination copies the completed file into private request storage and checks its size and SHA-256. It then archives that verified copy and restores it through the existing Moodle restore and seven-count verification flow. The original staged MBZ remains byte-for-byte intact. The archive uses a unique filename, and the submitted filename remains in the metadata JSON.
4. Destination echoes the transfer ID as `data.transfer_id`. A repeat of the same completed request returns the saved result when the restored course still exists. A previous incomplete attempt returns a conflict for manual review. Check the migration report before retrying with a new transfer ID.

Set a staging retention policy for abandoned uploads and verified backups still in the SFTP inbox. Allow disk space for the upload, private verification copy, archive and restore workspace. Restore still happens in the HTTPS request, so the gateway and PHP timeouts must allow it to finish.

Origin recovery uses authenticated POST requests to `/local/coursemigrator/status.php`. The endpoint identifies an existing receipt by the configured Origin URL, source course ID, and transfer ID or legacy filename. It returns a verified course only when the receipt is complete, the destination course exists, and the saved seven metadata counts match. The status endpoint never uploads or restores a course.
