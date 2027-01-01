# Backup and restore

The service `backup` saves the database and the uploaded pictures every day at 02:00 (`BACKUP_TIME`, time of the business). `sbs` below is the alias from [DEPLOYMENT.md](DEPLOYMENT.md).

## What happens every day

1. `pg_dump` makes a compressed dump, and `tar` packs the pictures.
2. Both are read back and get a checksum. Only then does the folder get its name, so an incomplete backup never looks like a good one.
3. Sunday's backup is also kept under `weekly/`, and the one of the first day of a month under `monthly/`.
4. Old backups are removed: everything of the newest 7 days stays, and 4 weekly and 3 monthly ones (`BACKUP_KEEP_*`). Extra backups on the same day never push out older days. If today's backup failed, nothing is removed.
5. With `BACKUP_REMOTE` the backup is copied to another computer and compared.

The folder `BACKUP_PATH` (`/var/backups/sbs`) is not a Docker volume, so `docker compose down --volumes` cannot delete it. Files can be read by root only.

A problem shows up in three places: the service `backup` becomes `unhealthy` after 26 hours without a good backup, `sbs logs backup` names the reason, and the file `last-failure` has the time.

```bash
sbs exec backup backup.sh                                  # now, for example before an update
sbs exec backup restore.sh list
sbs exec backup restore.sh verify daily/2027-01-02_020000  # restores into a temporary database and counts
```

Run `verify` once a month. A backup that was never restored is only a hope.

## Copy to another computer

Without it, a broken disk or a stolen account takes the shop and its backups.

1. Create the connection on any computer with `rclone config`, for example to an S3 bucket, Backblaze B2 or an SFTP server. Add a second remote of the type `crypt` on top of it, so the other side cannot read customer data. Keep its password outside of the server.
2. Copy the file to the server: `sudo install -m 600 rclone.conf /etc/sbs-rclone.conf`.
3. Set `RCLONE_CONFIG_FILE=/etc/sbs-rclone.conf` and `BACKUP_REMOTE=offsite-crypt:sbs`, then `sbs up -d backup`.
4. Switch on versions or "object lock" in the bucket, and give the account no right to delete. The backup only ever copies, so old files there are removed by a lifecycle rule of the bucket.

Also keep `.env.production` in a password manager. It is not part of the backup.

## Restoring

`restore.sh` never changes an existing database or a folder with files. It fills a new one, and you switch to it.

**A mistake in the data, or a failed update**

```bash
sbs exec backup backup.sh                                            # keep the present state too
sbs stop web app queue scheduler
sbs exec backup restore.sh database daily/2027-01-02_020000 sbs_restored
sed -i 's/^DB_DATABASE=.*/DB_DATABASE=sbs_restored/' .env.production
sbs up -d --wait
```

Check some orders and the stock. Sales made after the backup are missing and have to be entered again; the old database still has them. Remove the old database only weeks later.

**Pictures**

```bash
sbs run --rm --no-deps -v "$PWD/restored:/restore" backup restore.sh files daily/2027-01-02_020000 /restore
docker run --rm -v sbs_uploads:/to -v "$PWD/restored:/from:ro" alpine sh -c 'cp -an /from/. /to/ && chown -R 82:82 /to'
```

**The server is gone**

1. Install a new server with steps 1 to 3 of [DEPLOYMENT.md](DEPLOYMENT.md), with the **old** `.env.production`.
2. Copy a backup from the other computer to `/var/backups/sbs/daily/`: `rclone copy offsite-crypt:sbs/2027-01-02_020000 /var/backups/sbs/daily/2027-01-02_020000`.
3. `sbs up -d --wait postgres backup`, then restore the database and the pictures as above.
4. `sbs up -d --wait`, get a new certificate (step 4), and change the DNS record.

At most one day of sales is lost (the time since the last backup). For less, run `backup.sh` more often with cron; all of them stay for 7 days, so look at the free disk space.

## Development

```bash
docker compose exec -T postgres sh -c 'pg_dump -Fc -U "$POSTGRES_USER" "$POSTGRES_DB"' > sbs-$(date +%F-%H%M).dump
docker compose exec postgres sh -c 'createdb -U "$POSTGRES_USER" sbs_restore_test'
docker compose exec -T postgres sh -c 'pg_restore --no-owner -U "$POSTGRES_USER" -d sbs_restore_test' < sbs-2027-01-01-0800.dump
```
