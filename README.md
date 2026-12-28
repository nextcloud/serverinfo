<!--
 - SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Monitoring

[![REUSE status](https://api.reuse.software/badge/github.com/nextcloud/serverinfo)](https://api.reuse.software/info/github.com/nextcloud/serverinfo)

This apps provides useful server information, such as CPU load, RAM usage,
disk usage, number of users, etc. Check out the provided **Example XML output**
for the details.

The admin can look up this information directly in Nextcloud (Settings ->
Management-> Information) or connect an external monitoring tool to the
provided end-points.

## Installation

This app is part of the standard Nextcloud package and can be found in the
directory **nextcloud/apps/serverinfo**

## Operating system

The **Operating system** page shows what keeps the Linux distribution under
Nextcloud secure:

- pending updates, security fixes first, with the packages Nextcloud itself
  runs on (PHP, the web server, the database, Redis …) marked
- whether a reboot is needed, and why (a newer kernel, updated core libraries,
  the distribution asking for one), with live kernel patches taken into account
- whether the PHP serving Nextcloud still runs libraries that an update
  replaced, and which service to restart
- how long the release still receives security updates, and whether a paid
  extension (Ubuntu Pro or Debian ELTS) is active
- automatic updates, package list age, held packages, failed system services,
  time synchronisation, SELinux and AppArmor

Debian, Ubuntu, RHEL and its rebuilds, Fedora, openSUSE and SLES, Arch and
Alpine are supported. Inside Docker, Podman, Kubernetes or a snap the page says
what can and cannot be known from inside; LXC and systemd-nspawn guests are
treated like machines without a kernel of their own.

Nothing is installed or changed. Each command shown on the page is for the
admin to copy. To find out, the app reads `/etc/os-release`, `/proc` (uptime,
`/proc/1/cgroup`, its own process maps), `/sys/class/dmi/id`,
`/sys/kernel/livepatch`, the SELinux and AppArmor state under `/sys`, the
package manager's configuration, state and logs, `/run/reboot-required` and the
installed kernel modules. It runs the package manager's query commands (updates
only in simulation mode), `systemctl`, `timedatectl`, `chronyc` and
`systemd-detect-virt`. Anything it may not read or run is reported as unknown.

These queries stay offline, with one exception: on Arch, `checkupdates`
downloads the package databases from the mirrors in
`/etc/pacman.d/mirrorlist` into a temporary directory of the web server user,
and `arch-audit` fetches the security advisories from security.archlinux.org.
These are the only outbound connections the operating system status makes. To keep Arch offline as well, run
`occ config:app:set serverinfo os_allow_network --type=boolean --value=false`.
Pending updates then come from the databases root last synced, the age of
those databases counts as the package list age, and security fixes are not
told apart.

The status is collected by a background job once an hour, when background
jobs run from system cron; under AJAX or webcron the commands would hold a web
request for minutes. A status older than three job intervals (at least six
hours), or background jobs that do not run from system cron, count as a
warning, so an old all-clear is never shown as current. "Check now" on the page
queues a check for the next cron run and shows the result when it is done;
only one check runs at a time.

The hourly job asks the package manager for pending updates only when
something they depend on changed: it compares the modification times of the
installed-package database, the repository metadata and the package manager's
sources, pinning and lock configuration with those of the last run. If none
changed, it keeps the last list of pending updates, held packages and last
upgrade, and checks everything else (reboot, services, time sync) again. The
package manager is still asked at least once a day, and whenever a file cannot
be checked, the last query failed or was incomplete, more than 500 updates are
pending, or the updates came from the root helper. On Arch this only applies
with `os_allow_network` off, because `checkupdates` and `arch-audit` answer
from the network. "Check now" and `--refresh` below always ask the package
manager. Admins can also run:

```
occ serverinfo:os-status [--refresh] [--output=json]
```

The command shows how old the status is and when the pending updates were
last checked (`updatesCheckedAt`), and exits with 0, 1, 2 or 3 for ok,
warning, error and unknown, so it can be used as a monitoring check. Unknown means the status has not been
collected yet, or nothing is wrong but the pending updates could not be
determined. The same verdict appears as setup checks on Settings → Overview
(only for admins; sub-admins, who may load the setup checks too, get no
details), in a notification to admins when a concern escalates, and in the
**Server health** dashboard widget for admins. When something counts as a
warning or an error can be adjusted on the page.

Release support dates are bundled with the app (see
`build/update-os-support.php`, data from [endoflife.date](https://endoflife.date),
MIT License); the app never looks them up online.

### Root helper

The web server cannot see everything: only root can tell which services still
run code an update replaced, and only root can refresh the package lists. On
Fedora and other systems with dnf 5, only root can list pending updates at all:
dnf 5 would first copy its whole cache into the web server's home. The
optional script `bin/serverinfo-os-report` adds all of that. Run as root, it writes a
small JSON report that the app reads. It only reads the system; it never
installs, upgrades, restarts or reboots anything.

Install it outside the Nextcloud directory: the web server can write there, so
a root cron job pointing into it would hand the web server root.

Take the file from a freshly extracted release archive, not from the
installed app: the Nextcloud server archive, checked against the SHA-256 sum
or signature published next to it on download.nextcloud.com, or the app's own
release archive. A copy taken from `apps/serverinfo/bin` is safe from changes
made after copying, but not from a web server that was already compromised
and changed the file before. `cmp` shows whether the installed app's file
still matches the release. Repeat this when an update ships a newer helper
(the app then reports the installed helper as outdated). The release archive
does not contain this README; the same instructions are at the top of the
script.

Extract the file into a new directory that only you can enter, which
`mktemp -d` creates, so that no one can swap it before root installs it.
Remove that directory afterwards.

```
d=$(mktemp -d) &&
tar -xjf nextcloud-<version>.tar.bz2 -C "$d" nextcloud/apps/serverinfo/bin/serverinfo-os-report &&
sudo install -o root -g root -m 0755 "$d"/nextcloud/apps/serverinfo/bin/serverinfo-os-report /usr/local/sbin/ &&
rm -r "$d"
echo '17 */6 * * * root /usr/local/sbin/serverinfo-os-report --refresh --random-delay' | sudo tee /etc/cron.d/serverinfo-os-report
```

`--random-delay` waits up to 30 minutes first, so that servers sharing this
cron line do not all reach the package mirrors at the same minute; leave it
out when running the helper by hand. Where `flock` is available, a run that
finds another one still going exits without doing anything. Package manager
calls are stopped after a time limit where `timeout` is available.

The report is written to `/var/lib/serverinfo/os-report.json`. Use
`--output` and `occ config:app:set serverinfo os_helper_report_path --value …`
to put it elsewhere. Every directory on the way to the report must be owned
by root, writable by no one else and no symbolic link; the helper refuses to
write anywhere else, such as below /tmp or the Nextcloud directory. The app
ignores a report that anyone but root could have written, on the same rules
as far as open_basedir lets it check, one written before the last reboot or
on another host, one older than 26 hours, and one dated more than five
minutes in the future (a clock problem).

## API

The API provides a lot of information about a running Nextcloud
instance in XML or JSON format by using the following URL.

```
https://<nextcloud-fqdn>/ocs/v2.php/apps/serverinfo/api/v1/info
```

- To request the information in JSON append the url parameter `format=json`
- Use the url parameter `skipUpdate=true` to omit server updates.
- Use the url parameter `skipApps=true` to omit app updates (including available app updates will send an external request to the app store).
- Use the url parameter `skipOs=false` to include the operating system status.

The values that come from database queries (`nextcloud.storage`,
`nextcloud.shares`, `server.database` and `activeUsers`) are cached for five
minutes by default, so they can be up to that old; see
[Caching of the database statistics](#caching-of-the-database-statistics).
CPU, memory, PHP, PHP-FPM and the web server are read on every request; app
and server updates and the operating system status are not part of this cache.

The operating system status in `server.os` holds counts and flags only, never
package names, package or kernel versions, or advisories, so a leaked token
does not reveal what is unpatched. Values that could not be determined are
`null`:

```json
"os": {
    "state": "ok",
    "level": "warning",
    "collectedAt": 1792411200,
    "outdated": false,
    "name": "Ubuntu 24.04.3 LTS",
    "environment": "host",
    "container": null,
    "updates": { "classified": true, "security": 7, "total": 23, "pendingDays": 5, "held": 0 },
    "rebootRequired": true,
    "rebootPendingDays": 2,
    "phpRestartRequired": false,
    "servicesNeedRestart": null,
    "support": { "state": "supported", "ends": "2029-05-31", "daysLeft": 954 },
    "automaticUpdates": "enabled",
    "listsAgeHours": 4,
    "timeSynchronized": true,
    "failedUnits": 0,
    "helper": "absent"
}
```

### Example XML output:
```
<?xml version="1.0"?>
<ocs>
	<meta>
		<status>ok</status>
		<statuscode>200</statuscode>
		<message>OK</message>
	</meta>
	<data>
		<nextcloud>
			<system>
				<version>30.0.0.1</version>
				<theme/>
				<enable_avatars>yes</enable_avatars>
				<enable_previews>yes</enable_previews>
				<memcache.local>OC\Memcache\APCu</memcache.local>
				<memcache.distributed>none</memcache.distributed>
				<filelocking.enabled>yes</filelocking.enabled>
				<memcache.locking>OC\Memcache\Redis</memcache.locking>
				<debug>no</debug>
				<freespace>48472801280</freespace>
				<cpuload>
					<element>1.81</element>
					<element>1.39</element>
					<element>1.24</element>
				</cpuload>
				<mem_total>8183664</mem_total>
				<mem_free>5877568</mem_free>
				<swap_total>0</swap_total>
				<swap_free>0</swap_free>
				<apps>
					<!-- only with skipApps=false -->
					<num_installed>53</num_installed>
					<num_updates_available>1</num_updates_available>
					<app_updates>
						<files_antivirus>2.0.1</files_antivirus>
					</app_updates>
				</apps>
				<update>
					<!-- only with skipUpdate=false -->
					<lastupdatedat>1719244666</lastupdatedat>
					<available/>
				</update>
			</system>
			<storage>
				<num_users>7</num_users>
				<num_files>708860</num_files>
				<num_storages>125</num_storages>
				<num_storages_local>7</num_storages_local>
				<num_storages_home>7</num_storages_home>
				<num_storages_other>111</num_storages_other>
				<size_user_files>52613349376</size_user_files>
				<size_user_trashbin>1073741824</size_user_trashbin>
			</storage>
			<shares>
				<num_shares>1</num_shares>
				<num_shares_user>0</num_shares_user>
				<num_shares_groups>0</num_shares_groups>
				<num_shares_link>0</num_shares_link>
				<num_shares_link_no_password>0</num_shares_link_no_password>
				<num_fed_shares_sent>0</num_fed_shares_sent>
				<num_fed_shares_received>0</num_fed_shares_received>
				<permissions_4_1>1</permissions_4_1>
			</shares>
		</nextcloud>
		<server>
			<webserver>Apache/2.4</webserver>
			<php>
				<version>7.2.14</version>
				<memory_limit>536870912</memory_limit>
				<max_execution_time>3600</max_execution_time>
				<upload_max_filesize>535822336</upload_max_filesize>
			</php>
			<database>
				<type>mysql</type>
				<version>10.2.21</version>
				<size>331382784</size>
			</database>
		</server>
		<activeUsers>
			<last5minutes>2</last5minutes>
			<last1hour>4</last1hour>
			<last24hours>5</last24hours>
		</activeUsers>
	</data>
</ocs>

```

### Example JSON output:
```json
{"ocs":{"meta":{"status":"ok","statuscode":200,"message":"OK"},"data":{"nextcloud":{"system":{"version":"30.0.0.1","theme":"","enable_avatars":"yes","enable_previews":"yes","memcache.local":"OC\\Memcache\\APCu","memcache.distributed":"none","filelocking.enabled":"yes","memcache.locking":"OC\\Memcache\\Redis","debug":"no","freespace":48472944640,"cpuload":[0.84999999999999997779553950749686919152736663818359375,1.04000000000000003552713678800500929355621337890625,1.1699999999999999289457264239899814128875732421875],"mem_total":8183664,"mem_free":5877156,"swap_total":0,"swap_free":0,"apps":{"num_installed":53,"num_updates_available":1,"app_updates":{"files_antivirus":"2.0.1"}}},"storage":{"num_users":7,"num_files":708860,"num_storages":125,"num_storages_local":7,"num_storages_home":7,"num_storages_other":111,"size_user_files":52613349376,"size_user_trashbin":1073741824},"shares":{"num_shares":1,"num_shares_user":0,"num_shares_groups":0,"num_shares_link":0,"num_shares_link_no_password":0,"num_fed_shares_sent":0,"num_fed_shares_received":0,"permissions_4_1":"1"}},"server":{"webserver":"Apache\/2.4","php":{"version":"7.2.14","memory_limit":536870912,"max_execution_time":3600,"upload_max_filesize":535822336},"database":{"type":"mysql","version":"10.2.21","size":331382784}},"activeUsers":{"last5minutes":2,"last1hour":3,"last24hours":5}}}}
```

## Configuration

##### Background job to update storage statistics

Since collecting storage statistics might take time and cause slow downs, they are updated in the background. A background job runs once every three hours to update the number of storages and files, and the size of the users' files and trash bins in bytes. The interval can be overridden per app settings (the value is specified in seconds):

``php occ config:app:set --value=3600 serverinfo job_interval_storage_stats``

It is also possible to trigger the update manually per occ call. With verbose mode enabled, the current values are being printed.

```
php occ serverinfo:update-storage-statistics -v --output=json_pretty
{
    "num_users": 80,
    "num_files": 3934,
    "num_storages": 2545,
    "num_storages_local": 2,
    "num_storages_home": 2510,
    "num_storages_other": 33,
    "size_user_files": 52613349376,
    "size_user_trashbin": 1073741824
}
```

##### Caching of the database statistics

The storage and user counts, share counts, active users and the database type,
version and size take about 25 database queries, on MySQL including
`SHOW TABLE STATUS` and on PostgreSQL `pg_database_size()`. The API and the
admin page share one copy of them in the distributed memory cache, so a
monitoring system that polls every few seconds runs those queries at most once
per cache period. The values can therefore be up to that period old.

The period is 300 seconds by default and at most 3600; 0 turns the cache off:

``php occ config:app:set serverinfo statistics_cache_ttl --type=integer --value=60``

Without a memory cache (`memcache.local` or `memcache.distributed` in
`config.php`) nothing is cached.

##### Restricted mode (>= Nextcloud 28)

To obtain information about your server, the serverinfo app reads files outside the application directory (e.g. /proc on Linux) or runs system commands (e.g. df on Linux) without a shell and with a time limit of a few seconds each. 

If you don't want that (for example, to avoid open_basedir warnings) enable the restricted mode.

Enable:

``php occ config:app:set --value=yes serverinfo restricted_mode``

Disable:

``php occ config:app:delete serverinfo restricted_mode``

##### Show phpinfo (>= Nextcloud 28)

Enable:

``php occ config:app:set --value=yes serverinfo phpinfo``

Disable:

``php occ config:app:delete serverinfo phpinfo``
