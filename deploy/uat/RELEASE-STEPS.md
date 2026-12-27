# SIG TAMS UAT: test, copy and deploy a new version

How to take a code change to the UAT server `sig-icttimeapp1` (`192.168.4.87`).

- First installation of a server: `OFFLINE-DEPLOY-STEPS.md`
- Daily work, settings and problems: `SIG-TRUST-UAT.md`

| Step | Where | User | Time |
|---|---|---|---|
| 1. Prepare the version | Laptop (WSL) | you | |
| 2. Check the code | Laptop | you | 1 minute |
| 3. Build the package | Laptop, with internet | you | about 5 minutes |
| 4. Test the upgrade offline | Laptop | you | about 1 hour (2.5 minutes for each version) |
| 5. Commit and push | Laptop | you | |
| 6. Copy to the server | Laptop to server | `timetrack` | 1 to 10 minutes |
| 7. Install | Server | `sigtrust` | about 5 minutes, SIG TAMS stops for part of it |
| 8. Check | Server and browser | | 10 minutes |

**Do not copy a package that has not passed step 4.**

The examples update 1.1.12 to 1.1.13. Use your own numbers.

---

## 1. Prepare the version

1. One person or Claude session prepares a version at a time: they share the folder, `VERSION` and `dist/`.
2. See which version the server runs. The new package is built on top of it:

   ```bash
   ssh timetrack@192.168.4.87 'docker ps --format "{{.Image}} {{.Status}}" | grep attendance-api'
   ```

3. Put the new number in `deploy/uat/VERSION`. Never use a number again after its package was installed.
4. Add a row for the version to section 19 of `SIG-TRUST-UAT.md`, and describe new features in section 9.
5. For a new page or function, add a self-test in `scripts/attendance/`. For a new or changed route, add it to
   `scripts/attendance/routes-selftest.php`: two routes with the same method and path replace each other, and only
   that test sees it.

## 2. Check the code

```bash
cd ~/Projects/opencrvs-core-develop/sig-digital-trust
(cd apps/attendance-web && npx tsc --noEmit -p . && echo "web OK")
bash -n deploy/uat/uat.sh && echo "uat.sh OK"
git status --short
```

Look at a changed page in a browser too. The self-tests check the data, not the layout.

## 3. Build the package

```bash
python3 deploy/uat/build-package.py --update-from 1.1.12     # the version on the server
```

When the SIG Identity wallet changed, build its UAT APK first (`WALLET_ENV=uat ... scripts/build-wallet-apk.sh`,
section 7 of `SIG-TRUST-UAT.md`) and add `--wallet`: the package then carries it for the "Get SIG Identity" page.
Without `--wallet` the server keeps the APK it has.

The result is in `deploy/uat/dist/`, which is not in Git:

```
sig-trust-uat-1.1.13-update.tar          about 0.2 GB: only the images that changed
sig-trust-uat-1.1.13-update.tar.sha256   checksum
```

Copy the self-tests and the start script of this version at once, for step 4. If someone else (or another Claude
session) works in the same folder, later copies can belong to a different version:

```bash
T=~/sig-upgrade-test; mkdir -p $T/t; rm -f $T/t/*-selftest.php
cp scripts/attendance/*-selftest.php $T/t/ && cp deploy/uat/uat.sh $T/uat-new.sh
```

The build stops if it finds a password, key or test address of the laptop. After any code change, build and test
again.

## 4. Test the upgrade offline

This makes a copy of the server on the laptop: Ubuntu 24.04, no network, a fresh 1.1.1. It installs every update in
order and runs all self-tests. It does not touch the real server or the development system.

You need all the packages in `deploy/uat/dist/`: `1.1.1-offline`, and each update from 1.1.6. **Do not delete them from
the laptop.**

### Make the test (once)

```bash
mkdir -p ~/sig-upgrade-test && cd ~/sig-upgrade-test
cat > Dockerfile <<'END'
FROM ubuntu:24.04
RUN apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends iproute2 sudo procps >/dev/null && rm -rf /var/lib/apt/lists/*
END
docker build -t sigtrust-offline-test:24.04 .

cat > start-old.sh <<'END'
#!/usr/bin/env bash
# As sigtrust: start an older version with the newest start script. Before 1.1.13, the script did not wait
# for the database and could stop with "The attendance database was not made".
cd /opt/sigtrust/sig-trust-uat || exit 1
cp /u/uat-new.sh ./uat-new.sh; o=$(bash ./uat-new.sh start < /dev/null 2>&1); rm -f uat-new.sh
grep -q "All checks passed" <<<"$o" || { tail -8 <<<"$o"; exit 1; }
END

cat > selftests.sh <<'END'
#!/usr/bin/env bash
# In the test container: every self-test must end with exit code 0 and have at least one PASS line.
bad=0
for f in /u/t/*-selftest.php; do
  docker exec -i sig-trust-uat-attendance-api-1 php < "$f" > /tmp/out 2>&1; code=$?
  pass=$(grep -c '^PASS' /tmp/out)
  echo "$(basename "$f" .php): exit $code, $pass passed, $(grep -c '^FAIL' /tmp/out) failed"
  ((code == 0 && pass > 0)) || { bad=1; grep '^FAIL' /tmp/out || tail -5 /tmp/out; }
done
exit $bad
END

cat > test.sh <<'END'
#!/usr/bin/env bash
# In the test container, as root: test.sh <older updates...> <new version>
set -uo pipefail
app=/opt/sigtrust/sig-trust-uat; new=${!#}; old=("${@:1:$#-1}")
fail() { echo "FAILED: $*"; exit 1; }
as() { sudo -iu sigtrust "$@"; }
cd /var/tmp || exit 1
echo "== Install 1.1.1"
sha256sum -c sig-trust-uat-1.1.1-offline.tar.sha256 || fail checksum
mkdir -p /opt/sigtrust && tar -xf sig-trust-uat-1.1.1-offline.tar -C /opt/sigtrust && $app/install-server.sh > /tmp/install.log 2>&1
(setsid dockerd > /var/log/dockerd.log 2>&1 &)
for i in $(seq 60); do docker info > /dev/null 2>&1 && break; sleep 1; done
docker info > /dev/null 2>&1 || fail "Docker did not start"
as bash -c "cd $app && ./uat.sh init > /dev/null && sed -i 's/^DOMAIN=.*/DOMAIN=uat.sig.gov.sb/' uat.env && ./uat.sh init > /dev/null && ./uat.sh make-test-ca > /dev/null" || fail init
as bash /u/start-old.sh || fail "start 1.1.1"
for v in "${old[@]}" "$new"; do
  echo "== Update to $v"
  sha256sum -c "sig-trust-uat-$v-update.tar.sha256" || fail checksum
  as bash -c "cd $app && ./uat.sh backup < /dev/null 2>&1 | tail -1"
  as tar -xf "/var/tmp/sig-trust-uat-$v-update.tar" -C /opt/sigtrust || fail "extract $v"
  if [[ $v == "$new" ]]; then as bash -c "cd $app && ./uat.sh start < /dev/null 2>&1 | tail -3"   # with its own script
  else as bash /u/start-old.sh || fail "start $v"; fi
done
echo "== Self-tests"; bad=0
bash /u/selftests.sh || bad=1
[[ $(<$app/VERSION) == "$new" ]] || fail "the version is $(<$app/VERSION)"
as bash -c "cd $app && ./uat.sh status < /dev/null 2>&1 | tail -1" | tee /tmp/status
grep -q "All checks passed" /tmp/status || bad=1
((bad == 0)) && echo "RESULT: PASSED ($new)" || fail "see above"
END
```

### Run the test

Give all update numbers in order. The new version is the last one.

```bash
P=~/Projects/opencrvs-core-develop/sig-digital-trust; T=~/sig-upgrade-test
docker run -d --name sigtrust-offline-test --hostname sig-icttimeapp1 --privileged --network none \
  -v $P/deploy/uat/dist:/var/tmp:ro -v $T:/u:ro \
  -v /var/lib/docker -v /opt/sigtrust sigtrust-offline-test:24.04 sleep infinity
docker exec sigtrust-offline-test bash /u/test.sh 1.1.6 1.1.7 1.1.8 1.1.9 1.1.10 1.1.11 1.1.12 1.1.13 2>&1 | tee $T/result.log
```

The last line must be `RESULT: PASSED (1.1.13)`. The message `sudo: unable to resolve host` is normal: the test has
no network.

Then remove the test container, always before the next run:

```bash
docker rm -f -v sigtrust-offline-test
```

## 5. Commit and push

```bash
cd ~/Projects/opencrvs-core-develop/sig-digital-trust
git status --short          # only files of this change
git add <the files>
git commit -m "What changed (1.1.13)"
git push
```

**Never commit** `.env` files, `.local/`, `runtime/`, certificates, keys, the Entra client secret, or the output of
`./uat.sh users`.

## 6. Copy to the server

The laptop must be on the MoF network, by cable or VPN.

```bash
cd ~/Projects/opencrvs-core-develop/sig-digital-trust/deploy/uat/dist
rsync -P sig-trust-uat-1.1.13-update.tar sig-trust-uat-1.1.13-update.tar.sha256 timetrack@192.168.4.87:/var/tmp/
ssh timetrack@192.168.4.87 'cd /var/tmp && sha256sum -c sig-trust-uat-1.1.13-update.tar.sha256'
```

It must say `OK`. If the copy stops, run `rsync` again: it continues. **Do not install before the checksum is OK.**

## 7. Install on the server

SIG TAMS stops for some minutes. Choose a time when people are not clocking in or out.

1. Sign in with PuTTY as `timetrack`, then change to `sigtrust`. `timetrack` cannot open the application folder
   ("Permission denied").

   ```bash
   sudo -iu sigtrust
   ```

2. Wait for the prompt `sigtrust@sig-icttimeapp1`, then:

   ```bash
   cd /opt/sigtrust/sig-trust-uat
   cat VERSION                  # must be the version you built the update from
   ./uat.sh backup && tar -xf /var/tmp/sig-trust-uat-1.1.13-update.tar -C /opt/sigtrust && ./uat.sh start
   ```

The end must say `All checks passed`. If the server is more than one version behind, install each update in order.

The update keeps `uat.env`, `certs/`, `runtime/` and `backups/`. `start` updates the database.

## 8. Check

On the server, as `sigtrust`:

```bash
cat VERSION
./uat.sh status
```

In a browser, at `https://workforce-uat.sig.gov.sb` (`sigtams-uat` before 1.1.28):

- [ ] Sign in with a Microsoft account, and with a local account.
- [ ] Reports opens and shows today's clock-ins.
- [ ] The new function works as an administrator.
- [ ] An ordinary officer sees only their own records.
- [ ] A kiosk clock-in appears in the report.

Copy the new folder in `backups/` to a safe place that is not this server. It has all records **and all keys**.

Keep the last two update files in `/var/tmp`, and delete older ones.

## If something goes wrong

| Message or problem | What to do |
|---|---|
| `Permission denied` for `/opt/sigtrust/sig-trust-uat` | You are `timetrack`. Run `sudo -iu sigtrust` first |
| Checksum `FAILED` | The copy is not complete. Do step 6 again |
| `Images are missing (...)` | An update was skipped. Install the updates in order. Nothing was changed |
| `The attendance database was not made` | The database was still opening. Run `./uat.sh start` again. If this came from `backup`, the new version is not extracted yet: afterwards, run the whole install line again |
| `A part did not start` | `./uat.sh logs attendance-api` (or the part it names) |
| A page says "Request failed" | `./uat.sh logs gateway` and `./uat.sh logs attendance-api` |

Leave passwords, keys and staff details out of messages when you ask for help.

### Go back to the version before

The safest way is to correct the problem in a new version. If the system cannot be used and you must go back:

**This deletes everything recorded after the backup, clock-ins included.** Tested offline on 27 December 2026, from
1.1.28 back to 1.1.27, but not on the real server. Use the backup made just before the update: its `VERSION` file must
show the older version.

```bash
cd /opt/sigtrust/sig-trust-uat
ls backups/                                                        # the backup from just before the update
cat backups/<name>/VERSION                                         # must show 1.1.12
tar -xf /var/tmp/sig-trust-uat-1.1.12-update.tar -C /opt/sigtrust  # the older version
./uat.sh restore backups/<name>                                    # asks you to type "restore"
```

**From 1.1.28 back to 1.1.27:** after `restore` (it also puts back `uat.env` from the backup), check that `uat.env`
does not say `ATTENDANCE_NAME=workforce`. If it does, set `sigtams` and run `./uat.sh start`. Version 1.1.27 answers
on one main name and `sigtime-` only, so with `workforce` the `sigtams-` address would stop working.
