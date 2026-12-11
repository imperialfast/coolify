---
type: added
version: 4.8.0-rc.1
---
Scheduled database backups for the databases in a Docker Compose application ([#7528](https://github.com/coollabsio/coolify/issues/7528))

- The `Backups` page of a Compose application now lists the databases found in its Docker Compose file, with their scheduled backups, executions and an option to add a schedule
- A database that disappears from the Compose file keeps its settings and schedule: the backups are skipped until the service comes back, or until the user deletes the database
- A production deployment of a Compose application does not start while one of its database backups is running: the deployment fails with a message, so a backup is never interrupted by a redeploy
- A server transfer moves the databases of a Compose application and their backup schedules
