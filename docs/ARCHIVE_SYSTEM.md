# Archive System Documentation

## Overview

The Archive System prevents accidental permanent data loss by implementing soft deletes with full archiving capabilities. Instead of permanently deleting data, records are marked as deleted and can be retrieved, restored, or permanently deleted later.

## Features

- **Soft Deletes**: Records are marked as deleted but not removed from the database
- **Data Recovery**: Admins and SuperAdmins can restore archived records at any time
- **Archive Tracking**: Complete audit trail of all archived records with timestamps
- **Permanent Deletion**: Option to permanently delete archived records when no longer needed
- **Archive Statistics**: Dashboard showing counts of archived records
- **Retention**: Records are kept two years from the day they were archived, then
  backed up to a checked ZIP and removed — see
  [BACKUP_AND_RETENTION.md](BACKUP_AND_RETENTION.md)

## How It Works

### Archiving Process

1. **Deletion**: When a record is deleted, it's marked with a `deleted_at` timestamp
2. **Logging**: A record is created in the `archive_log` table documenting:
   - Table name
   - Record ID
   - User who archived it
   - Timestamp
   - Archive reason

3. **Archiving**: The record is hidden from regular views but remains in the database

### Restoration Process

1. **Archive View**: Admin/SuperAdmin can view archived records in the Archive page
2. **Restore Option**: Click "Restore" to recover any archived record
3. **Instant Recovery**: Record becomes active again and is returned to normal views

### Permanent Deletion

1. **Confirmation**: Requires explicit confirmation from user
2. **Irreversible**: Permanently removes from database
3. **Last Resort**: Should only be used when records are truly no longer needed

## Database Tables

### Main Tables with Archiving

- **document_requests**: Stores student document requests
- **announcements**: Stores system announcements

### Archive Tables

- **archive_log**: Audit trail of all archived records
- **archived_document_requests**: Backup of archived document requests (optional, for data redundancy)
- **archived_announcements**: Backup of archived announcements (optional, for data redundancy)

## Column Reference

### deleted_at Column
- Added to tables: `document_requests`, `announcements`
- Stores timestamp of deletion
- `NULL` = Active record
- Non-NULL value = Archived record

### archived_by Column
- Stores ID of user who archived the record
- Helps track who deleted what

## Usage for Admins

### Accessing Archive

1. Navigate to **Admin Panel → Archive & Deleted Records**
2. Two tabs available:
   - **Archived Requests**: Shows all deleted document requests
   - **Archived Announcements**: Shows all deleted announcements

### Restoring Records

1. Click the **Restore** button next to any record
2. Confirm the restoration
3. Record is immediately restored to active status

### Permanently Deleting Records

1. Click the **Delete** button next to any record
2. Carefully read the confirmation message
3. Confirm permanent deletion
4. Record is permanently removed

## Setup Instructions

### 1. Initialize Archive Tables

Run the archive setup script:

```sql
-- Run archive_setup.sql in MySQL Workbench or command line
mysql -u root -p documate < archive_setup.sql
```

### 2. Verify Installation

Check that archive tables exist:

```sql
SHOW TABLES LIKE 'archive%';
```

Expected tables:
- archive_log
- archived_document_requests

### 3. Test Archive Functionality

1. Delete a record normally
2. Go to Archive page
3. Verify record appears in archived list
4. Test restore functionality
5. Verify record reappears in main list

## API Functions

### ensureArchiveTables($db)
Creates archive tables if they don't exist.

```php
ensureArchiveTables($db);
```

### archiveRecord($db, $table, $recordId, $userId, $reason)
Archives a record to the archive_log.

```php
archiveRecord($db, 'document_requests', 'REQ-123', 1, 'Student request outdated');
```

### restoreRecord($db, $table, $recordId, $userId)
Restores an archived record.

```php
restoreRecord($db, 'document_requests', 'REQ-123', 1);
```

### getArchivedRecords($db, $table, $limit)
Retrieves archived records from a specific table.

```php
$archived = getArchivedRecords($db, 'document_requests', 100);
```

### getArchiveStats($db)
Returns count of archived records by type.

```php
$stats = getArchiveStats($db);
// Returns: ['archived_requests' => 5, 'archived_announcements' => 2]
```

## Best Practices

1. **Regular Reviews**: Periodically review archived records
2. **Backup Before Permanent Delete**: Keep backups before permanent deletion
3. **Track Reasons**: Always note why records were archived
4. **Audit Trail**: Use archive_log for compliance and auditing
5. **Retention Policy**: Establish when to permanently delete old archives

## Troubleshooting

### Archive Page Shows Error
- Check that archive tables exist
- Run `archive_setup.sql` again
- Clear browser cache and reload

### Can't Restore Record
- Verify the record exists in archive_log
- Check user permissions (must be admin/superadmin)
- Check database connection

### Missing Archived Records
- Verify `deleted_at` column exists
- Check that `WHERE deleted_at IS NOT NULL` queries work
- Run table inspection query

## Security Considerations

- Archive records can only be viewed by Admins and SuperAdmins
- All archive actions are logged with user IDs
- Permanent deletion requires explicit confirmation
- Archive_log provides audit trail for compliance

## Future Enhancements

- Automatic archive cleanup after X days
- Export archived records to external storage
- Archive reason templates
- Batch restore/delete operations
- Archive search and filtering
