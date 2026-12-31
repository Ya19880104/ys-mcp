# YS MCP: UpdraftPlus backup tool pack

These tools are available only when UpdraftPlus (the free version is enough) is installed and active on the site. Use them to view recent backups, trigger a **database-only** backup, and check backup progress.

Restoring, deleting backups and changing UpdraftPlus settings are **not provided**: restoring overwrites the whole site, deleting backups removes your way back, and the settings contain remote storage accounts and keys. Ask the user to do these on UpdraftPlus's own screens.

## Tools

| Tool | Risk | Approval | Purpose |
|------|------|------|------|
| `ys-mcp__updraftplus-status` | Read-only | No | The most recent backups (time, content, size, where they are stored), remote storage types, schedule, running backup, and the "back up before destructive operations" setting |
| `ys-mcp__updraftplus-backup-db` | Write | Requires approval by default (an administrator can change it to automatic) | Trigger one database-only backup; returns a `job_id` immediately and the backup runs in the background |
| `ys-mcp__updraftplus-job-status` | Read-only | No | Check progress and result with a `job_id` |

Responses never contain backup file names, the backup directory path, or any remote storage account or key; for remote storage only the type name is given (e.g. "Amazon S3", "Google Drive"). Each backup is referred to by a job ID starting with `ud-`.

## Before large or destructive changes

1. Call `updraftplus-backup-db` (if approval is required, wait for the user to approve, then resend with the same parameters plus `_ys_approval_id`).
   - Remote upload follows the site's UpdraftPlus settings; `nocloud: true` stores it locally only.
   - It is refused when a backup that includes the database is already running; the response gives that backup's job ID, so just check that one instead.
2. Check with `updraftplus-job-status` every 15–30 seconds; it is finished only when `state` becomes `done` (sites with a large database may take several minutes).
   - `queued`: in the queue, waiting for the site's cron to start it. If it has not started after the backup timeout set on the site (at least 5 minutes, 30 minutes by default), it becomes `failed` and `error` gives the reason (commonly the site's cron is not running).
   - `running`: backing up; `progress` is the current stage.
   - `done`: the database backup is complete; if `upload_progress` has a value, the files are ready locally and are still being uploaded to remote storage.
   - `failed`: `error` gives the reason (e.g. the backup directory is not writable, timeout). Tell the user the reason; do not pretend a backup was made.
3. Start making changes only after it is complete.

Every backup counts toward UpdraftPlus's retention number, and backups that are too old are rotated out. Do not keep making backups just to be safe.

## Back up first after a destructive operation is approved (site setting)

After an administrator turns on "Back up the database with UpdraftPlus before running destructive operations" under "YS Toolbox → MCP Settings → OAuth and advanced settings" (on by default when UpdraftPlus is active):

- When a destructive tool that requires approval (including tools that "always require approval") creates a request, the approval request says "After approval, the database is backed up first (UpdraftPlus). The operation runs once the backup finishes."
- "Also back up first for operations that always require approval but are not destructive" on the same page is on by default. If an administrator turns it off, operations that "always require approval" but are not destructive (e.g. creating users, sending password reset emails, changing site settings) run as soon as they are approved, and the approval request does not mention a backup; destructive operations are still backed up first. `pre_destructive_backup.always_approval` in `updraftplus-status` is this setting.
- The site starts the backup as soon as a person clicks approve. When you resend with the same parameters plus `_ys_approval_id`:
  - Backup finished: it runs as usual, and the audit log records the backup's job ID.
  - Still running: the site waits at most 20 seconds; if it is still not finished, `approval_backup_running` is returned and the approval request is **not** used up. Wait 30 seconds to a few minutes, then send it again with exactly the same parameters (including `_ys_approval_id`).
  - Failed or timed out: `approval_backup_failed` is returned and the operation was **not executed**. Tell the user the reason and ask them to click "Retry backup" on the approval request; resend after the backup completes.
- If there is already a successful database backup within the configured number of minutes (10 by default), that one is used and no new backup is made; the approval request states which one is used. If that backup is older than this period when you resend, the site makes a new backup.
- When UpdraftPlus itself is already backing up the database (scheduled or started by the user), the site waits for that one to finish and does not make a separate backup.
- When the account's approval rule is "No approval needed (run directly)", destructive operations that would otherwise require approval do not wait for a person: on the first call the system approves a request on your behalf (the preview says "The approval rule does not require approval, so the system approved it. The database is backed up first (UpdraftPlus), and the operation runs once the backup finishes.") and starts the backup. If the backup finishes within 20 seconds the operation runs directly; otherwise `approval_backup_running` and the approval request number are returned, and you resend as described above with the same parameters plus `_ys_approval_id`.
- Destructive tools whose grant is set to automatic, with no approval, are not backed up first; to be safe, call `updraftplus-backup-db` yourself first.

When the site does not have UpdraftPlus, approval requests for destructive operations say "Back up the database before you approve this."; in that case these tools are not available, so ask the user to back up through their host or in another way.

## Common responses and what to do

| Response | What to do |
|------|--------|
| `ys_mcp_updraft_busy` | A database backup is already running. Use the job ID in the response to check its progress. |
| `approval_backup_running` | Wait a moment and resend with the same parameters; no need to request approval again. |
| `approval_backup_failed` | Not executed. Tell the user the reason and ask them to click "Retry backup", or to fix the cause (e.g. backup directory permissions). |
| `failed` + 「網站排程…沒有執行」 (the site's cron… did not run) | The site's WP-Cron is not running. Ask the user to check the host's system cron, or that the site gets normal traffic. |
| These tools are not available | UpdraftPlus is not active on the site, or it has not been granted to you. Ask the user to handle it. |
