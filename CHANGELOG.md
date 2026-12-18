# Changelog

Copied by the build from the <CHANGES> block of unraid-timetable.plg; edit the .plg, not this file.

## 2026.12.18a
- Author shown as luuvasara.

## 2026.12.16c
- A run that goes on past midnight is marked as overlapping on each day only where it meets another job on that day: a check from Saturday into Sunday that meets a job on Saturday only is no longer marked on Sunday.
## 2026.12.16b
- Jellyfin tasks are now found: Jellyfin names its task files as a GUID with dashes, and only names without dashes were read, so no Jellyfin task was shown.
- A parity check that runs now in its cumulative window: only the rest of today's window counts as time it can still work today, so the part of the next day is drawn when the check needs it.
- Unraid's "every 7th day" resume counts from the start of each check, as Unraid does, not from the last check's start: the parts of the next check fall on the right days.
- "Starts again soon after it finishes" follows a check that pauses through its windows: an 8-hour check in 4-hour parts, set to Monday and Tuesday, still runs when Tuesday's start comes. The text gives its length from start to end with its pauses.
- Plan tab: a check that starts before its increment window runs from its start until the pause, as on the Timeline, and Unraid's every-7th-day parts fall on every 7th day; jobs it meets in that time are counted.
- Plan tab: the changes are listed in an order in which each one can be made with only the ones above it made, without two jobs meeting that do not meet now. A change that needs the ones below it says so.
- A share whose cache setting is empty or a word Unraid does not write is shown as not known, instead of as on its pool only. The live share list is read with the quoted names Unraid writes.
- A schedule for a pool that is gone, in a .cron file that holds other schedules, says to remove that line and keep the file; deleting the file is suggested only when it holds nothing else.
- Many heavy jobs that start a few minutes apart no longer make the Timeline page run out of memory: past 500 overlap spans, overlaps that touch are drawn as one band. A job's run is still marked as overlapping only where that job meets another one.
## 2026.12.16a
- Nothing changes in what the plugin shows or does: the test servers use example names and an example parity check history, and the notes of 2026.12.10a to 2026.12.11d and the README say more exactly what the plugin does.
## 2026.12.12a
- The installer now shows a short description of the package (name, purpose, summary and homepage).
- The shared About tab and drive map parts are brought up to date; nothing changes in what the plugin shows or does.
## 2026.12.11d
- The part of a cumulative parity check (or a Parity Check Tuning increment) is drawn and counted only on the days a check can be unfinished: after each scheduled start until the check's length is used up, and from today on when var.ini says a check is running or paused now. It was counted every day, with a hatched bar on every day, also when no check was unfinished.
- A parity check's length is measured on the parity size the array has now: a check of an older, smaller parity drive took less time and is left out (ex. the one check of today's larger parity drive, not the median with older checks of a smaller one). A check that pauses says so, ex. "16 h per part, 44 h in total (measured)", not "16 h (measured)".
- A server with no parity disk and no array disk shows no parity check, and no finding or plan move is built on one; a note names the schedule file that is still there. With data disks but no parity disk the check is shown as what Unraid runs, a read-check of the array disks.
- Appdata Backup stops only containers that exist and are running, as Docker lists them: a name in its settings with no container, and containers that are only created, exited or paused, are no longer counted; a container it has no entry for is counted with its defaults.
- "Starts again soon after it finishes" compares the next start with the end of the whole check, not of its first part: a two-day check that pauses at 16:30, set to Sunday and Tuesday, still runs when Tuesday's start comes.
- A finding that happens several times on one day counts days: a check that meets five mover runs in one night says nothing more, not "and 5 more times in the next 35 days"; findings on several days say "and on 2 more days".
## 2026.12.11c
- Cron times as Unraid's own cron reads them (each case run on the crond of Unraid 7.4.1). "5/10" is minute 5 only; it was shown as 5, 15, ... 55. A range may wrap past the end: "23-7/2" runs at 23, 1, 3, 5 and 7, "fri-mon" Friday to Monday; these were refused. A line that sets both a day of the month and a weekday, ex. "0 3 1 * mon", never runs on Unraid, so it is no longer shown on either day, and the list says why.
- @hourly, @daily, @weekly, @monthly and @yearly are counted from the job's last run, not from midnight, so they are listed under "Not on the clock" with their period, not drawn at 00:00. Unraid's cron refuses them without a name (ID=...) and does not know @midnight or @annually; those lines are listed as never running.
- Parity check increments every 7 days: the 7-day test of the resume line is worked out at each start time, as the shell does it when the line starts, not at noon. A resume early or late in the day showed on the wrong days.
- Scripts in /etc/cron.daily and the other run-parts folders are jobs only when run-parts runs them: executable, no backup ending (.bak, .new, ~ and the like), no space in the name. The others are named in the notes.
- Finding the overlaps of many jobs at the same time takes much less memory, with the same findings. Where many pairs overlap at once, the chart names three and counts the rest.
- The day buttons show the keyboard focus ring again, and a printed page has each day's heading.

## 2026.12.11b
- Plan tab: a plan is never worse than leaving things as they are. With quiet days, 11a moved the parity check into the night, where it met the nightly Plex window and the nightscans, and the meetings went up. Every move is now weighed over all kinds of meetings (data at risk counts 100 speed meetings, stopped containers 10) and is taken only when it adds no more weighted meetings than it removes; a move that adds none must free quiet hours. A plan that is not strictly better than now shows "No change suggested" with the costs.
- When the quiet hours and the meetings pull apart, the page says so in "Quiet hours or fewer meetings": which job stays, how many quiet hours a week a move would free, and which meetings it would add. The meetings win. Each move also states its trade-off: the meetings it adds, with their days after the move and now, and the meeting days it removes, which count for more; a move that adds none says so.

## 2026.12.11a
- App schedules are read only for containers that exist, from Docker's own container list. A template left behind by a removed container gave a job of its own; a repair tool's template that pointed at Plex's folder showed Plex's maintenance window twice, and the Plan tab offered to move the copy. A stopped container counts only when it is set to start with the array.
- Two containers that share one settings file are one job that names both, ex. "Plex maintenance window (plex, plex-second)".
- Only Plex server images count as Plex (Plex Inc, linuxserver, hotio, binhex); Plex helpers such as plex-utills, plex-dbrepair, Tautulli and Kometa are not read as a Plex server.
- The note for an app folder that is not read says why: a folder not found on its share's pool says so and is not looked for on the array (that could wake a disk); only a folder on an array share is called an array folder.
- A scrub or balance schedule left behind for a pool or array disk that is gone, or that is now another file system (ex. a btrfs scrub of a disk that is xfs now), is no longer a job: it is left out of the timeline, the overlaps and the plan and has no link to a device page. A warning names the file and how to remove it (delete the file and run /usr/local/sbin/update_cron, what Unraid does itself). The file system in a job's name comes from the device, not from the schedule line.
- The "Where:" texts point at the pages as they are: Bazarr's schedule is under Settings > Application, tab Scheduler (Disk Indexing), and Appdata Backup, Auto Update Applications and User Scripts are under Settings > User Utilities.
- Plan tab: "No quiet hours" is a new choice and the default when none is chosen, as when a server may be loud is the owner's choice. The plan then only keeps jobs from overlapping and moves nothing for noise; the header says "Quiet hours: none". A choice saved in the browser is kept. Each choice has a reason and an example.
## 2026.12.10a
- New Plan tab: a ranked list of moves that keeps jobs from getting in each other's way and keeps quiet nights (22:00 to 08:00), quiet days (07:00 to 23:00, for cheaper night power) or your own hours free of heavy disk work. Data safety first, then stopped containers, then speed, then spin-ups; each move is checked over the next 12 months so it makes no new overlap, and names the page and field to change. A week before and after the plan is drawn. Nothing is changed for you.
- Read for the first time: the Plex maintenance window, the Jellyfin chapter-image and trickplay tasks, Bazarr's subtitle indexing, and nightscan times for Sonarr and Radarr. Only those settings are kept, read from the container template or from a /config folder on a pool; access tokens and API keys in the same files are never kept or shown.
- Appdata Backup's sources and destination are matched against your shares and pools: a backup that reads one pool and writes to a remote share is no longer reported as array work, as a backup during a parity check, or as a backup during a scrub or balance of another pool.
- An hourly Mover Tuning run with a fill threshold is no longer counted as waking the disks every hour.
- New warning: a backup that stops a container during its app's own maintenance window. App tasks that meet one heavy job are one finding that names them; two app tasks at once are not a finding (the media disks spin up once for both).
## 2026.11.12h
- The mover finding now says that a running parity check does not stop the scheduled mover; only the Move button is greyed out.
- With Mover Tuning set not to move during a parity check, an overlap is shown as a skipped mover run (information), and a warning appears when a check that runs for more than a day, or a check paused between nightly parts on older Mover Tuning versions, keeps the mover from running for days.
- New warnings: a parity check set to start on days close together, so it starts again soon after it finishes; a pool or array-disk scrub or balance during a parity check; the same command in two crontabs, so it runs twice.
- New information: a scrub and a balance of the same pool at once; a job that is still running when S3 Sleep may put the server to sleep; crontab lines that are in no schedule file on the flash drive and are gone after the next rebuild.
- Appdata Backup names the containers it stops ("Stops 12 containers at 03:00: plex, sonarr, ... (+4 more)") in its row, its tooltip and its findings.
- Recognised: the QNAP Hardware temperature history sample, the FolderView Plus scheduled folder backup, and sysstat's system activity data and daily report.
- On today's timeline the "Now" label has its own strip above the hours, so it no longer covers an hour label.
- Text read from other plugins' files is checked and escaped everywhere it is shown; settings of the wrong type are skipped, and very large logs are read only in part.
## 2026.11.12g
- User scripts whose folder name has spaces showed as "scripts"; they now show their own name, also in tooltips. A script's description file is shown in its tooltip.
- Pool maintenance has names: "Balance, pool ssd (btrfs)", "Scrub, pool ssd (btrfs)", "Scrub, pool tank (zfs)", with the options in words and a link to the pool's page. A btrfs scrub takes its length from the server's last scrub record.
- Other unrecognised jobs show what they act on, not only the script name. NUT UPS statistics and the Appdata Cleanup Plus purge timer are recognised.
- Findings that repeat every hour or every day say so ("every hour, at :17") instead of a count in the hundreds, and a window that only runs while a parity check is unfinished says that. Heavy jobs that run every 30 minutes or less often keep their bars.
## 2026.11.12f
- First release.
- Settings, Timetable shows every scheduled job on the server: Unraid's parity check, mover, TRIM and checks, User Scripts, Appdata Backup, auto updates, Fix Common Problems, Parity Check Tuning, Mover Tuning, S3 Sleep, and any other line in the crontab.
- Timeline: the next 7 days, one row per job, from the start to the expected end; the week at a glance; and the runs later in the month.
- List: the next 10 runs, and every job with the file and line it comes from, when it runs and how long it takes.
- Findings: jobs that overlap where it matters, such as the mover during a parity check or a backup that stops containers while the mover runs, each with the reason and an example.
- The length of a run comes from the server's own history where there is one (parity check history, the system log, the plugins' logs); otherwise the assumption is shown.
- Read-only: it changes no setting and runs nothing. Each job links to the page where it is set up.
