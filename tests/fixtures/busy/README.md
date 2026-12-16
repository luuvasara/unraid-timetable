Example data of a server with an array of two btrfs disks
scrubbed and balanced at 03:00, a monthly parity check in Parity Check Tuning increments 00:30-16:30, a daily
appdata backup at 04:30 from a pool-only share to a network share, Mover Tuning hourly with a fill threshold,
and media apps with their own task times. Names, paths, containers and values are example data.
var/run/docker.sock is a plain file holding what Docker's GET /containers/json?all=1 answers (the collector reads a plain file there in test runs); var/lib/docker/unraid-autostart is Unraid's autostart list.
