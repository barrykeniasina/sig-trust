# SIG CRVS on the UAT server: install guide and deployment record

This document has two parts:

- **Part 1, Install guide (sections 1 to 11):** how to install and run the offline package.
- **Part 2, Deployment record (sections 12 to 21):** the decisions, the problems, the status and the history of
  the UAT deployment on `uat-mhacrvsapp1`.

The package installs OpenCRVS for Solomon Islands, the credential issuer (Inji Certify), the verifier
(Inji Verify) and the MOSIP test services on one Ubuntu server. The server is the issuer: it makes its
own keys, and no key comes from another computer.

**Use made-up data only. This server is not ready for real records** (see section 11).

Last update: 17 December 2026. Current package: **0.9.5**.

## Contents

**Part 1: Install guide**

1. [What you need](#1-what-you-need)
2. [DNS](#2-dns)
3. [Certificate](#3-certificate)
4. [Copy the package](#4-copy-the-package)
5. [Prepare the server](#5-prepare-the-server)
6. [Install](#6-install)
7. [Check the installation](#7-check-the-installation)
8. [Firewall](#8-firewall)
9. [Daily work](#9-daily-work)
10. [If something goes wrong](#10-if-something-goes-wrong)
11. [Limits of this version](#11-limits-of-this-version)

**Part 2: Deployment record**

12. [Status](#12-status)
13. [The UAT server](#13-the-uat-server)
14. [Decisions](#14-decisions)
15. [Container addresses](#15-container-addresses)
16. [Problems and solutions](#16-problems-and-solutions)
17. [Next steps](#17-next-steps)
18. [Requests to other teams](#18-requests-to-other-teams)
19. [Package versions](#19-package-versions)
20. [Tests before the deployment](#20-tests-before-the-deployment)
21. [Record of events](#21-record-of-events)

[Appendix A: Copies of the public W3C files](#appendix-a-copies-of-the-public-w3c-files)

---

# Part 1: Install guide

## 1. What you need

| Item | Value |
|---|---|
| Server | Ubuntu 24.04, x86-64, 4 to 8 CPU cores |
| Memory | 16 GB |
| Disk | 100 GB free. The package and the images use about 30 GB |
| Ports in | 443 and 80, from the internal network only. 22 (SSH) for administrators |
| Internet access | **Not necessary.** The package has all images, the Docker installation files, and copies of the public W3C files that the issuer reads (appendix A) |
| Domain | One internal domain, for example `crvs-uat.sig.gov.sb` |

Choose the domain before you start. The name of the issuer goes into each credential. If the domain
changes later, all credentials stop working and you must install again.

## 2. DNS

Ask the DNS administrator for these 6 names. All of them point to the internal IP address of the server.

| Name | Use |
|---|---|
| `registry-<domain>` | OpenCRVS for staff |
| `login-<domain>` | Login |
| `config-<domain>` | Country configuration |
| `files-<domain>` | Documents |
| `issuer-<domain>` | Credential issuer, `did:web:issuer-<domain>` |
| `verify-<domain>` | Check of a credential |

A record for only `<domain>` is not enough. The names have a dash, not a dot, before the domain, so that a
certificate for `*.sig.gov.sb` is valid for them. Check it from a staff computer:

```bash
nslookup registry-crvs-uat.sig.gov.sb
```

## 3. Certificate

One certificate must be valid for all 6 names. For the domain `crvs-uat.sig.gov.sb`, the
wildcard certificate for `*.sig.gov.sb` is correct. Get the approval of its owner first: its private key protects
all `sig.gov.sb` sites. Copy the key directly between the servers, never through e-mail or chat.

| Choice | Result |
|---|---|
| **A. Public certificate, checked through DNS (recommended)** | Computers and phones trust it. The server stays closed to the internet |
| B. Certificate from the internal CA of the government | Computers that have the CA trust it. The SolID app on phones does not |
| C. `./uat.sh make-test-ca` | For a first test only. You must install `certs/ca.crt` on each test computer. The SolID app on phones does not trust it |

**SolID (the wallet app):** Android apps do not trust a CA that a user installs, unless the app permits it. So use choice A
if you want to test with phones.

## 4. Copy the package

The package is one large file (about 3.2 GB). From your computer, on the office network (use your own user
name and the address of the server):

```bash
scp sig-crvs-uat-0.9.5-offline.tar sig-crvs-uat-0.9.5-offline.tar.sha256 <user>@<server>:/var/tmp/
```

If the copy stops, use `rsync -P` with the same names: it continues where it stopped. You can also use a USB
disk.

On the server, check the copy and extract it:

```bash
cd /var/tmp && sha256sum -c sig-crvs-uat-0.9.5-offline.tar.sha256     # must show: OK
sudo mkdir -p /opt/crvs
sudo tar -xf sig-crvs-uat-0.9.5-offline.tar -C /opt/crvs
```

## 5. Prepare the server

```bash
sudo /opt/crvs/sig-crvs-uat/install-server.sh
```

**Container addresses:** the standard addresses of Docker (`172.17.x.x` and more) are in use on the MoF
network. A server that uses them stops answering those computers, also through SSH. So the script sets
`10.250.220.0/24` and `10.250.224.0/20` (up to `10.250.239.255`) before it starts Docker. Ask the network
team to reserve them (section 15). To use other addresses, change `BRIDGE` and `POOL` in `install-server.sh` first, and
make `/etc/docker/daemon.json` the same. The CRVS containers use `10.250.224.0/24`
(`CONTAINER_SUBNET` in `uat.env`). `./uat.sh status` shows the addresses in use.

The script installs Docker from the package, sets one kernel setting for the search engine, and makes the user
`crvs`. It also shows a note if the server has too little memory or disk. Do not install `docker.io` from Ubuntu.

Members of the `docker` group have full control of the server, so add only administrators.

Do all the next steps as the user `crvs`, in this folder:

```bash
sudo -iu crvs
cd /opt/crvs/sig-crvs-uat
```

## 6. Install

1. Make the settings file, and set the domain in it:

   ```bash
   ./uat.sh init
   nano uat.env          # DOMAIN=crvs-uat.sig.gov.sb
   ```

   If the server has more than one network address, set `BIND_ADDRESS` to the internal one.

2. Make the passwords and the keys:

   ```bash
   ./uat.sh init
   ```

3. Add the certificate. Put these files in `certs/`:

   | File | Content |
   |---|---|
   | `certs/server.crt` | The certificate, then the intermediate certificates (PEM) |
   | `certs/server.key` | The private key (PEM, without a password) |
   | `certs/ca.crt` | Only for an internal CA: the certificate of the CA |

   For a first test without a certificate, run `./uat.sh make-test-ca`.

4. Start the system:

   ```bash
   ./uat.sh start
   ```

   The first start loads the images (10 minutes or more on a slow disk), makes the databases, registers the credential types, and loads the
   provinces, the wards, 27 offices and health facilities, and 28 test users. If a step fails, correct the
   cause and run `./uat.sh start` again. It continues safely.

5. When `./uat.sh status` is OK, you can delete the two large files to get about 6 GB of disk back:
   `/var/tmp/sig-crvs-uat-0.9.5-offline.tar` and `images/images.tar`. Keep a copy of the package on another
   computer, because you need it to install again.

## 7. Check the installation

```bash
./uat.sh status          # all lines must show OK
./uat.sh check-issuer    # issues and checks a made-up credential
./uat.sh users           # the users and the passwords
```

Then, from a staff computer:

| Step | Expected result |
|---|---|
| Open `https://login-<domain>` | The login page, with no certificate warning |
| Log in as `g.kwanairara`. The 2FA code is `000000`. Then choose a PIN of 4 digits (not `1111` or `1234`) | The home page of a Local Registrar |
| Declare and register a birth with made-up data | The record gets a registration number |
| Open `https://issuer-<domain>/.well-known/did.json` | The `id` is `did:web:issuer-<domain>` |
| Open `https://verify-<domain>` | The verifier page |
| Restart the server (`sudo reboot`), wait 5 minutes, then run `./uat.sh status` | All lines show OK |

Main test users (all use the test password from `./uat.sh users`):

| User | Role |
|---|---|
| `r.zama` | Hospital clerk |
| `p.fono` | Registration agent |
| `g.kwanairara` | Local registrar |
| `s.maelanga` | Provincial registrar |
| `m.haomae` | Registrar-General |
| `j.campbell` | System administrator. It has its own password. **Do not change this password or delete this user:** the adoption and marriage checks use it |

### Add made-up sample records

This adds 100 births (75 on time, 25 late), 20 marriages, 10 adoptions and 20 deaths, with the same steps as the
web pages. It takes about 6 minutes. You can stop it and run it again: it continues, and it makes no record two
times. Use it only on a test server.

```bash
./uat.sh sample-data all         # or, for example: ./uat.sh sample-data births 10
./uat.sh sample-data status      # how many are ready
./uat.sh sample-data list        # the names and the registration numbers
```

To delete the sample records, delete all data with `./uat.sh reset`, then install again.

## 8. Firewall

Docker opens its ports before the `ufw` rules, so `ufw` does not protect ports 80 and 443. Limit them in the
network firewall: permit 443 and 80 from the internal network only, and refuse all access from the internet.
No other part of the system has a port on the network.

The operator page for credential messages is only on the server. To see it, use an SSH tunnel from your own
computer, then open `http://127.0.0.1:4590`:

```bash
ssh -L 4590:127.0.0.1:4590 <user>@<server>
```

## 9. Daily work

| Task | Command |
|---|---|
| Check the system | `./uat.sh status` |
| See the log of one part | `./uat.sh logs events` |
| Stop, and start again | `./uat.sh stop`, then `./uat.sh start` |
| New certificate | Replace `server.crt` and `server.key` in `certs/`. With a public certificate, delete `certs/ca.crt` and `certs/ca.key`. Then `./uat.sh stop` and `./uat.sh start` |
| Backup | `./uat.sh backup` |
| Restore | `./uat.sh restore backups/<name>` |
| Delete everything | `./uat.sh reset` (it asks for the domain first) |

**Backup:** the system stops for a short time, so do it outside working hours. The backup has all records
**and all keys**. Copy it to a safe place that is not this server. Without the key of the issuer, nobody can
revoke or renew the credentials that this server issued.

For a backup each night at 01:00, run `crontab -e` as `crvs` and add this line. The script does not delete
old backups, so check the free disk space.

```
0 1 * * * cd /opt/crvs/sig-crvs-uat && ./uat.sh backup >> backups/backup.log 2>&1
```

**Update to a new package:** check the file with `sha256sum -c` first. Then, as the user `crvs`:

```bash
./uat.sh backup
tar -xf /var/tmp/sig-crvs-uat-<new version>-offline.tar -C /opt/crvs
./uat.sh start
```

A package with `-update` in its name has no images, so it is small. Use it only when the new version has the
same images. If images are missing, `start` says so and changes nothing.

`uat.env`, `certs/`, `runtime/` and `backups/` stay as they are.

## 10. If something goes wrong

| Problem | Solution |
|---|---|
| SSH stops when Docker starts | Docker uses addresses of the office network. On the console of the server: `sudo systemctl stop docker.socket docker`, then `sudo ip link delete docker0`. SSH works again. Set `/etc/docker/daemon.json` (section 5), then start Docker |
| `Docker does not answer` | Log out and log in again after `usermod`, or run `sudo systemctl start docker` |
| `The certificate is not valid for ...` | The certificate does not have all 6 names. Use the `*.sig.gov.sb` certificate, or ask for one with the 6 names |
| `ports are not available`, or port 80 or 443 is in use | Another web server runs. Find it with `sudo ss -ltnp`, then stop it |
| The status is OK on the server, but a staff computer cannot open the page | Check DNS (section 2) and the network firewall (section 8) |
| The browser shows a certificate warning | The computer does not trust the CA (section 3) |
| `check-issuer` fails at the issue step | Look at "Local copies of the W3C files" in `./uat.sh status`. Then see `./uat.sh logs certify` |
| `The package is damaged` | The copy is not complete. Copy the file again and check it with `sha256sum -c` |
| `The images were not loaded` | The disk is full, or Docker stopped. Check `df -h`, then run `./uat.sh start` again |
| `The issuer name changed` | The keys have the old name. Use the old domain, or `./uat.sh reset` and install again |
| A part does not start | `./uat.sh logs <part>`. The parts are in `compose.yaml` |

## 11. Limits of this version

| Limit | Meaning |
|---|---|
| **Two-factor login is off** | The code is always `000000`. The automatic adoption and marriage checks log in with it, so it cannot be switched on yet |
| **No email or SMS** | The system runs in test mode and sends nothing. New users get the test password |
| **MOSIP and eSignet are test services** | A UIN from them is not a real national ID. The "Authenticate" button on the forms does not work |
| No internet | Ubuntu and Docker get no security updates. Ask the server team for an internal update server |
| Keys are files on the server | There is no hardware key store (HSM) |
| SolID (the wallet app, before: SI Wallet) | One app works with one server only. The UAT app and the demo app replace each other on a phone. Build it for this server: `SI_WALLET_SETTINGS_HOST=https://issuer-<domain> mosip/si-wallet-brand/build-apk.sh` |
| Nurse app (SI Birth Notify 0.3.0) | One app works with one server only. It does not encrypt the births that wait to be sent. Build it for this server: `BIRTH_NOTIFY_SERVER=https://registry-<domain> nurse-app/build-apk.sh` |
| Free birth certificate | The server accepts a second request for a free birth certificate, although the web app hides it |

**Do not use this server for real records.** Use it for real records only after the conditions in
`PILOT-ENTRY-CHECKLIST.md` are met.

---

# Part 2: Deployment record

## 12. Status

**CRVS 0.9.5 runs on the server with the new names (`login-crvs-uat.sig.gov.sb`) and the public certificate
`*.sig.gov.sb`.** The user tests with made-up births started. The next actions are in section 17.

| Item | Status |
|---|---|
| Offline package | 0.9.5 is ready and tested |
| Package 0.9.5 on the server | Copied, checked and installed |
| Docker on the server | Version 29.10.2 runs. `docker0` uses `10.250.220.0/24`, and SSH works |
| CRVS on the server | 0.9.5 runs. From an office computer, the login, settings and issuer addresses answer with a trusted certificate |
| DNS | The 6 new names point to `192.168.4.85` on all 3 DNS servers |
| Server memory | 8 GB. 16 GB is necessary |
| Container addresses | In use by Docker on this server. They look free. The network team must confirm and reserve them |
| Public certificate | `*.sig.gov.sb` (Sectigo, until 3 March 2027) is on this server and on `uat-sigamisapp1`. The approval of the owner is not recorded yet |
| Wallet app | SolID works on a phone with this server. The full path passed on 17 December 2026 |

## 13. The UAT server

One server runs these systems for user tests with **made-up data only**:

- OpenCRVS, with the Solomon Islands configuration
- the credential issuer (Inji Certify). The server is the issuer and makes its own keys
- the credential verifier (Inji Verify)
- test versions of MOSIP and eSignet

| Server item | Value |
|---|---|
| Name | `uat-mhacrvsapp1` |
| Address | `192.168.4.85/23`. The DNS record is correct |
| System | Ubuntu 24.04, 6 CPU cores, 8 GB memory, 86 GB free disk |
| Domain | `crvs-uat.sig.gov.sb` |
| Issuer | `did:web:issuer-crvs-uat.sig.gov.sb` (from package 0.9.5) |
| Folder | `/opt/crvs/sig-crvs-uat`, owner `crvs` |

## 14. Decisions

| Decision | Reason |
|---|---|
| Use our own Docker Compose package and script (`uat.sh`) | One server, and one set of commands to install, check, back up and restore |
| The server is the issuer | Credentials do not depend on another computer |
| Install completely offline | The firewall stops HTTPS from the server to the internet |
| Keep copies of the public W3C files on the server | The issuer and the verifier need them for each signature. Without copies, they must reach `www.w3.org` and `w3id.org` (appendix A) |
| Use `10.250.220.0` to `10.250.239.255` for containers | The standard Docker addresses are in use on the office network |
| Start with a test certificate | The trial could start before the real certificate was available |
| Use names with a dash (`login-crvs-uat...`), not a dot | A certificate for `*.sig.gov.sb` covers one level of names only |

## 15. Container addresses

| Use | Range |
|---|---|
| Docker's own network (`docker0`) | `10.250.220.0/24` |
| CRVS and other container networks | `10.250.224.0/20`, in parts of 256 addresses. CRVS uses `10.250.224.0/24` |
| Not used by Docker, but reserve it with the rest | `10.250.221.0` to `10.250.223.255` |

**Check on 16 December 2026, from an office computer:** none of the 5,120 addresses answered a ping, and the
80 addresses that we looked up have no DNS name. A firewall can hide devices from this check, so only the
network team can confirm that the range is free.

## 16. Problems and solutions

| Problem | Cause | Solution |
|---|---|---|
| The server could not download Docker or the images | The firewall resets HTTPS connections. DNS works | The offline package has all images, the Docker files and the W3C files |
| A second marriage with the same return number in small letters was registered | A new server compares capital and small letters exactly | Corrected in version 0.9.1, with new tests |
| SSH stopped during the installation | Docker took `172.17.0.0/16`. The office Wi-Fi uses `172.17.200.0/24`, so the server sent its answers into Docker | New container addresses (section 15). In version 0.9.4, the installer sets them before Docker starts, and `compose.yaml` has the CRVS range |

## 17. Next steps

### Finished: the server connection and Docker

The server has `/etc/docker/daemon.json` with the new addresses, and Docker started after that. If SSH stops
again when Docker starts, see section 10.

### Finished: package 0.9.5 and the public certificate

The trial (0.9.2) was deleted. Package 0.9.5 is installed with the real certificate.

### Final checks

1. Restart the server, wait 5 minutes, and run `./uat.sh status`.
2. Delete the temporary copy of the private key: `shred -u ~/crvs-cert/server.key && rm -r ~/crvs-cert`
   (as `mhasupport`).
3. Run `./uat.sh backup`, and copy the result to a different, safe computer.
4. Increase the memory to 16 GB before other people use the system.

## 18. Requests to other teams

| Team | Request |
|---|---|
| Network | Confirm and reserve `10.250.220.0` to `10.250.239.255` |
| Network | Finished: the DNS records of the 6 names |
| Network | Permit ports 80 and 443 to the server from the office network only |
| Server | Increase the memory from 8 GB to 16 GB |
| Server | Supply Ubuntu and Docker security updates, for example from an internal update server |
| Certificate owner | Approve the use of the `*.sig.gov.sb` certificate on this server. Renew it on both servers before 3 March 2027 |

## 19. Package versions

| Version | Change | Use |
|---|---|---|
| 0.9.0, 0.9.1 | They downloaded the images. 0.9.0 had the marriage defect | Deleted from the build computer |
| 0.9.2 | First complete offline package | On the UAT server. It is correct there, because `daemon.json` has the new addresses. Deleted from the build computer |
| 0.9.3 | The installer sets the container addresses | Deleted. Replaced by 0.9.4 |
| 0.9.4 | `compose.yaml` also has the CRVS range, and `./uat.sh status` shows the addresses | Replaced by 0.9.5 |
| **0.9.5** | New names with a dash, for the `*.sig.gov.sb` certificate | **Use this one for each new installation** |

The package files are too large for git. They are in `deploy/uat/dist/` on the build computer. Each one has a
`.sha256` file to check the copy. To make a package, run `python3 deploy/uat/build-package.py --folder`, test the
folder, then run the same command with `--pack`.

| File | SHA-256 |
|---|---|
| `sig-crvs-uat-0.9.2-offline.tar` | `37db2c74e8e754670cbf51f37898b7e2ab181e7ace340143c5afcdb49aa6969f` |
| `sig-crvs-uat-0.9.5-offline.tar` | `b5d3a0aec61aa78f10399bbf5490083c46f2f0c17a844a0303d30a30c89578fc` |

## 20. Tests before the deployment

We tested on a clean Ubuntu 24.04 container with no internet access, on the build computer.

| Test | 0.9.2 | 0.9.4 and 0.9.5 |
|---|---|---|
| Install Docker from the package | Passed | Passed |
| Start: 24 of 24 services, all status checks | Passed | Passed |
| Issue a credential, verify it, and refuse a changed copy | Passed | Passed |
| Pilot tests | 321 passed, 1 expected failure, 7 known gaps | The same result |
| Restart, with the same data and issuer key | Passed | Passed |
| Backup, delete and restore, with the same data and issuer key | Passed | Passed |
| Container addresses in the new range | Not tested | Passed, also after the restart and the restore |

The expected failure is smoke test check 8. It compares the settings with the demo, and the UAT settings are
different. The package file has exactly the folder that we tested.
For 0.9.5 we used an imitation `*.sig.gov.sb` certificate, because the private key of the real one was not available.

**Test on the real server (17 December 2026, done by the project owner):** a credential was issued from a
registered birth, saved in SolID on a phone, shared, and accepted by the verifier page.

**Not tested yet:** a restart of the real server, and the web pages in a browser without internet access.

## 21. Record of events

| Date | Event |
|---|---|
| 15 December 2026 | Packages 0.9.0 and 0.9.1 made |
| 16 December 2026 | 0.9.1 tested. Server checked: no HTTPS to the internet, 8 GB memory, no Docker |
| 16 December 2026 | Offline package 0.9.2 made, tested and copied to the server |
| 16 December 2026 | Docker installation started. SSH stopped because of the address conflict |
| 16 December 2026 | New address range chosen and checked |
| 16 December 2026 | Docker installed on the server with the new addresses. SSH works |
| 16 December 2026 | Package 0.9.4 made and fully tested. Older packages deleted from the build computer |
| 16 December 2026 | CRVS started on the server. All status checks and the issuer check passed |
| 16 December 2026 | DNS records for the 6 new names added. Package 0.9.5 with the new names made and tested |
| 17 December 2026 | Package 0.9.5 in use on the server with the public certificate. Wallet app renamed to SolID for UAT |
| 17 December 2026 | Full path passed on the real server: OpenCRVS, issuer, SolID on a phone, verifier |
| 17 December 2026 | SolID shows only "Scan & Download Card" under "Add new card". The issuer name "Farmer Issuer" (a MOSIP sample) is corrected with `fix-issuer-name.sh`, tested on a copy of the server |
| 17 December 2026 | `sample-data.sh` made: 100 births, 20 marriages, 10 adoptions and 20 deaths. On an empty copy of the server, all 150 were registered in 7 minutes. A repeat run added nothing |
| 17 December 2026 | SI Birth Notify 0.3.0 (nurse app) made for UAT. Its sending tests passed on a copy of the server: 9 of 9, with genuine and changed QR codes. Fixed: the app had no camera permission. The project owner then sent birth notifications from a phone to the real server |

---

## Appendix A: Copies of the public W3C files

The issuer and the verifier read these files before they sign or check a credential. They use the names
`www.w3.org` and `w3id.org`. On the UAT server, the proxy answers to these two names inside Docker and
gives these copies, so the server does not need the internet. The files are in `deploy/uat/contexts/`. The
folder is the host name, then the path.

Do not change a file: the signature of each credential depends on the content. Copied on 16 December 2026.
The checksum of `ns/credentials/v2` is the one that W3C publishes in the VC Data Model 2.0 standard
(`59955ced...2734`).
