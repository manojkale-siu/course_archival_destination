# Course Migrator Destination

The receiver accepts two transports at `/local/coursemigrator/receive.php`. Existing Origins can continue to POST the multipart `mbz` and `metadata` fields with their current receiver token. SFTP-enabled Origins upload the backup to the server's SSH/SFTP service and POST only the metadata.

## Dashboard and report

Site administrators can select **Course Migrator** under **Site administration → Plugins → Local plugins**, then use **View report** or **Course Archival Dashboard**. The administrative pages, report export, and interactive actions require a site administrator account. The receiver and reconciliation endpoints authenticate automated Origin requests with the shared token.

The dashboard shows distinct restored courses still present on Destination, completion by institute, the latest outcome for each source course, and the measured size of retained backup files. Archive storage includes readable MBZ paths referenced by receipts. Volume archived includes the subset linked to successful restores. These values describe compressed archive files. Origin disk space reclaimed is unavailable to Destination.

The report shows 50 rows per page. **Created from** and **Created to** include the selected dates in the administrator's Moodle timezone and apply to CSV exports as well. Click the linked Destination course ID in **Restore Status** to open the course.

The report's **Restore** action opens the saved MBZ under `/data/coursemigrator` using the recorded category hierarchy and filename. The Moodle PHP worker needs read access to the MBZ and access through the archive directories.

Starting with Destination v1.1.15, HTTPS uploads are archived with a `https-<receipt-id>-` prefix and a shortened readable part of the uploaded name. The submitted filename is stored separately for existing Origin status requests. SFTP keeps its transfer-specific filename. Both transports create a new archive file exclusively, so an occupied archive path cannot be overwritten.

The receiver and the report's Restore action check the source course ID in the extracted `moodle_backup.xml` before creating a course. A missing or mismatched ID stops the restore. This also protects retries of older receipts that share an archive filename. Earlier archives and receipt mappings are retained during upgrade.

## Shared authentication and SFTP setup

Open **Site administration → Plugins → Local plugins → Course Migrator Receiver**. The **Shared Origin authentication token** field retains the saved value from the previous release. Use that same value on LMS DEV and future Origins. It authenticates legacy multipart uploads, SFTP metadata, and status checks. The server returns HTTP 503 while the token setting is empty. Use the shared token only on trusted Origins because they all have the same HTTPS access.

Configure Origin to upload to the SFTP path that resolves to `/data/temp` on the Destination server. If the SFTP account is chrooted, its visible path may differ. The SSH account needs upload, stat and rename access to the inbox. Destination PHP needs read access to the completed file and write access to temporary storage and `/data/coursemigrator`. SSH authentication remains separate from the shared HTTPS token.

## Transfer and verification

Starting with Destination v1.1.18, site administrators can select **Recheck now** beside an existing restore in the Destination report. The result appears under the restore status. This verifies the retained MBZ against the existing course. Origin picks up the result through its normal verification workflow and remains responsible for cleanup.

The hourly **Recheck Course Archival Destination restores** task queues one ad hoc verification for each latest eligible receipt that still needs checking. It skips receipts that passed and receipts checked in the previous hour, including checks requested by Origin. Site administrators can also run the batch from Moodle's Scheduled tasks page or from the Destination Moodle directory:

```sh
php admin/cli/scheduled_task.php --execute='\local_coursemigrator\task\verification_cron'
php admin/cli/adhoc_task.php --classname='\local_coursemigrator\task\verify_restore'
```

Destination v1.1.17 verifies important file references from the retained MBZ by course or activity and by file area. The checks cover assignment uploads and online-text files, grading attachments and final annotated PDFs, course materials, forum files, and supported quiz/question files. Older receipts get their activity file manifest on the next Origin verification run. Missing expected references fail verification in their own activity. Temporary annotation files, ownerless question references, and broad inventory differences are reported as warnings.

Destination v1.1.16 takes the expected course-file count from the validated MBZ instead of the live Origin file count. It counts files in the backed-up course, activity and block contexts and checks known question file mappings against the question records present in the backup. Expected counts from retained archives are saved separately from the original Origin statistics. Verification compares counts; file sizes and checksums of restored images are available for troubleshooting.

When cron finds a missing or overwritten archive, Origin v1.4.13 can send the original MBZ saved in its Moodle course backup area. Destination validates the Origin site, course ID and submitted backup name, then saves the MBZ under a fresh filename and updates the uniquely matched receipt. The recovery request keeps the existing restored course so Origin can recheck it during the same job.

1. Origin uploads `<id>.part` with SFTP and renames it to `<id>.mbz` after checking the byte count.
2. Origin sends an authenticated HTTPS form POST with JSON in the `metadata` field. The `transfer` object contains the `sftp` protocol, the 32-character lowercase hexadecimal ID, the byte size, and the lowercase SHA-256 digest.
3. Destination copies the completed file into private request storage and checks its size and SHA-256. It archives that verified copy, restores the course through Moodle, and verifies the restored course counts. The original staged MBZ remains byte-for-byte intact. The archive uses a unique filename, and the submitted filename remains in the metadata JSON.
4. Destination echoes the transfer ID as `data.transfer_id`. A repeat of the same completed request returns the saved result when the restored course still exists. A previous incomplete attempt returns a conflict for manual review. Check the migration report before retrying with a new transfer ID.

After a verified restore, updated Origins remove the matching staged MBZ over SFTP once Destination confirms the archive copy. Failed or unverified attempts and older staged files remain available for review. Allow space for the upload, verification copy, archive and restore workspace. Restore runs in the HTTPS request, so gateway and PHP timeouts must allow it to finish.

On SELinux hosts, keep the persistent file-context rule for the dedicated /data/temp inbox. New files created there normally inherit its type. The Moodle PHP worker needs read access to the inbox. Keep relabeling at the server policy level and verify the label on any newly transferred file if access fails again.

Origin recovery uses authenticated POST requests to the read-only status endpoint. It locates the original receipt by the submitted Origin URL, source course ID, and transfer ID or legacy filename. If the restored course exists, it compares its current statistics against the saved source counts and returns the course ID and any mismatches. This allows a reviewed Destination repair to be verified on the next Origin recovery run.

Starting with Destination v1.1.11, an Origin can provide the saved shortname and category hierarchy to resolve multiple receipts for the same backup. Destination checks the current course and its full category path. It accepts one matching restored course when its matching receipts agree on the backup and saved counts. Unresolved matches are still reported as ambiguous.

Destination v1.1.12 also checks earlier successful receipts for the same Origin course when the requested backup has no successful matching receipt. A course linked to an earlier backup must match the exact shortname and category path and have a retained archive. When no course occupies the requested shortname and no restore is pending for it, the status endpoint can authorize Origin to resend its saved backup. The receiver serializes plugin restores for the same shortname.

Starting with Destination v1.1.9, the receiver and the status endpoint both verify six counts: enrolled users, course files, activities, attendance activities, attendance sessions, and feedback activities. Moodle account Private files are outside the standard course backup and are excluded from collection and verification. The upgrade preserves saved receipts and metadata. When rechecking older receipts, Destination ignores the old Private files count and checks the six course counts.

Starting with Destination v1.1.10 and Origin v1.4.8, the course-file queries exclude `assignfeedback_editpdf/partial`. Standard Moodle course backups omit these intermediate PDFs. The queries still count `readonlypages` and original submission files. A recheck uses the source totals saved with the original backup.
