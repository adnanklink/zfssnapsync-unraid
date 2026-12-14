# Verification

Build the test runtime at the repository root. The Dockerfile pins the PHP and
Node base images, Chromium packages and Playwright dependency. A custom test
image must also provide rsync for migration copy and verification cases.

```sh
docker build -t snapsync-test-runtime:production-readiness -f tests/runtime/Dockerfile .
python3 tests/run.py ci
python3 tests/run.py flash
```

The runner freezes a checkout, compares the acceptance input digest before and
after capture, and runs each suite in a new network-isolated Docker container.
It mounts the snapshot read-only and copies the plugin to its installed paths
inside the container. It resolves the tag once and runs the inspected image ID.
Use `SNAPSYNC_TEST_IMAGE` to select a prepared image.

Results go to a unique directory under `/tmp` or an unused path specified by
`--output`. Keep `results.json` together with the unedited logs. The report
records the image ID, input digest, Git revision and dirty flag, command, profile,
exit code, duration in seconds and log SHA-256. Nonzero exits (including 77),
PHP diagnostics, skip markers and missing PASS or OK markers fail verification.
Look for zero `phpDiagnostics`, `skips` and `missingSuccess` for every suite.

- `ci` combines `unit`, `endpoints`, `browser`, `syntax` and `package`.
  A focused `--filter substring` run cannot satisfy a full acceptance gate.
- `flash` uses disposable storage. Two suites copy `tests/runtime/boot` into
  fresh root-owned Docker volumes, mount them read-only at `/boot`, verify
  that mount and remove the volumes after execution. The third needs mount
  capability to populate and remount an isolated tmpfs read-only. None of these
  suites exposes host ZFS devices. The fixtures include a disabled Auto schedule.
- `zfs` and `all` require compatible ZFS userland, `/dev/zfs`,
  `ZFSAS_DISPOSABLE_POOL_TEST=1` and an existing, absolute
  `ZFSAS_POOL_FIXTURE_ROOT` dedicated to disposable file vdevs.
  **Only run these groups on the designated disposable-pool host.** Containers
  share its ZFS kernel. Each suite mounts a unique directory at the same path
  on host and container. The report records that path. Inspect GUIDs before
  cleaning up failed tests. Successful runs must leave no fixture pools.
  The standard PHP/browser image lacks ZFS userland.

The deterministic suites exercise coordinator restart, cancellation and replay,
10,000-task admission, a 30,000-task daemon under a 128 MiB limit with slow
status readers, and Chromium submissions through PHP at 550 and 1,100 rows.
Migration cases include real rsync with simulated Docker and ZFS commands.
The boot fixture exercises the installed event hook, cron refresh failure,
the actual recovery delay and both directions of package lock contention.
It stops before storage access and checks that cron children release the locks.
SSH fixtures use real OpenSSH and simulated storage. See
[host acceptance](../docs/host-acceptance.md) for real storage, Unraid, external
WebGUI and measured soak requirements.

When changing Chromium, choose a Debian security archive timestamp containing
the exact browser and chromium-common versions. Change both pins together and
rebuild. Missing pinned dependencies must fail the build. Keep the immutable
image ID alongside release evidence.
