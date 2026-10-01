# Archive System - Installation Summary

## What Was Implemented

A comprehensive **Archive System** has been added to your Document Management System. This prevents permanent data loss by using soft deletes instead of hard deletes.

## Files Created/Modified

### New Files
- ✅ `archive_setup.sql` - Database schema for archive tables
- ✅ `admin/archive.php` - Admin archive management interface
- ✅ `superadmin/archive.php` - Superadmin archive management interface
- ✅ `ARCHIVE_SYSTEM.md` - Complete documentation

### Modified Files
- ✅ `includes/config.php` - Added archive helper functions
- ✅ `admin/dashboard.php` - Added archive quick action link
- ✅ `superadmin/dashboard.php` - Added archive quick action link

## How to Enable

### Step 1: Run the Database Setup

Import the archive schema into your MySQL database:

```bash
# From command line
mysql -u root -p documate < archive_setup.sql

# OR manually run in MySQL Workbench:
# 1. Open archive_setup.sql
# 2. Copy all SQL
# 3. Paste into MySQL Workbench
# 4. Execute
```

### Step 2: Test the System

1. **Login** as Admin or SuperAdmin
2. **Delete** a document request or announcement normally
3. **Go to Dashboard** → Click **"Archive"** in Quick Actions
4. **Verify** the deleted record appears in the Archive page
5. **Test Restore** by clicking the Restore button
6. **Verify** the record reappears in the main list

## Features Available

### For Admins & SuperAdmins

**Archive Management Page** (`archive.php`)

- View all archived document requests
- View all archived announcements
- Restore any archived record in one click
- Permanently delete records (with confirmation)
- See archive statistics
- Sort and view deletion dates

### Dashboard Enhancement

- Quick action link to Archive in main dashboard
- Archive stats showing total archived records
- One-click access to manage deleted data

## Key Functions

Located in `includes/config.php`:

```php
// Initialize archive tables
ensureArchiveTables($db);

// Archive a record
archiveRecord($db, 'document_requests', 'REQ-123', $userId, 'Reason');

// Restore a record
restoreRecord($db, 'document_requests', 'REQ-123', $userId);

// Get archived records
$archived = getArchivedRecords($db, 'document_requests', 100);

// Get statistics
$stats = getArchiveStats($db);
```

## Database Schema Added

### Tables Created

1. **archive_log** - Audit trail of all deletions
   - Tracks: what was deleted, when, by whom, and why
   - Stores full record data in JSON format

2. **archived_document_requests** - Backup table for requests
   - Optional, for data redundancy

### Columns Added

- `deleted_at` - Timestamp when record was deleted
- `archived_by` - User ID who archived the record

## Archive Workflow

```
User Deletes Record
    ↓
Record marked with deleted_at timestamp
    ↓
Entry created in archive_log
    ↓
Record hidden from normal views
    ↓
Admin can view in Archive page
    ↓
Choose: Restore OR Permanently Delete
```

## How Soft Delete Works

**Before**: Records deleted permanently
- `DELETE FROM document_requests WHERE id = 'REQ-123'`
- Data lost forever

**After**: Records archived/soft deleted
- `UPDATE document_requests SET deleted_at = NOW() WHERE id = 'REQ-123'`
- Record hidden but recoverable
- All queries use `WHERE deleted_at IS NULL`

## Best Practices

1. **Regular Reviews**: Check archive monthly for old records
2. **Permanent Cleanup**: Delete really old archives (6+ months)
3. **Backup First**: Always backup before permanent deletion
4. **Audit Trail**: Use archive_log for compliance reporting
5. **Document Reasons**: Always note why records were deleted

## Accessing Archive Pages

### Admin
- Dashboard → Quick Actions → Archive
- OR Direct URL: `/Doc1/admin/archive.php`

### SuperAdmin
- Dashboard → Quick Actions → Archive
- OR Direct URL: `/Doc1/superadmin/archive.php`

## Troubleshooting

### Archive tables don't exist
**Solution**: Run `archive_setup.sql` script again

### Can't see deleted records in archive
**Solution**: Make sure records were actually deleted (not just filtered)

### Restore button doesn't work
**Solution**: Check browser console for errors, verify database connection

### Database error when accessing archive page
**Solution**: Run `archive_setup.sql` to create missing tables

## Support & Documentation

See `ARCHIVE_SYSTEM.md` for:
- Detailed API reference
- Database schema explanation
- Troubleshooting guide
- Security considerations
- Future enhancement ideas

## Security Notes

- Archive pages only accessible to Admin/SuperAdmin roles
- All archive actions logged with user ID
- Permanent deletion requires explicit confirmation
- Archive_log provides complete audit trail

## Next Steps

1. ✅ Run archive_setup.sql
2. ✅ Test deletion → archive → restore workflow
3. ✅ Set up regular archive maintenance schedule
4. ✅ Train staff on using archive system
5. ✅ Monitor archive_log for compliance

---

**Archive System Installation Complete!**

Your system now safely archives deleted data instead of permanently removing it. Users can recover accidentally deleted records up to the retention period you set.
