# Deployment record: CRVS UAT server

This file records the decisions, the problems and the status of the UAT deployment. The installation steps
are in [DEPLOY.md](DEPLOY.md).

Last update: 16 December 2026

## 1. Status

**The system is not running on the server yet.** The package is on the server. The Docker installation was
cut off when the SSH connection stopped (section 5). The next action is the recovery in section 6.

| Item | Status |
|---|---|
| Offline package | Ready and tested |
| Package 0.9.2 on the server | Copied, checked and extracted |
| Docker on the server | Installation was cut off. Set the new addresses, then run the installer again |
| CRVS on the server | Not started |
| DNS record `*.crvs-uat.sig.gov.sb` | Not found at the last check. Only `crvs-uat.sig.gov.sb` exists |
| Server memory | 8 GB. 16 GB is necessary |
| Container addresses | Look free. The network team must confirm and reserve them |
| Public certificate | Not available. The trial uses a test certificate |

## 2. What we are deploying

One server runs these systems for user tests with **made-up data only**:

- OpenCRVS, with the Solomon Islands configuration
- the credential issuer (Inji Certify). The server is the issuer and makes its own keys
- the credential verifier (Inji Verify)
- test versions of MOSIP and eSignet

| Server item | Value |
|---|---|
| Name | `uat-mhacrvsapp1` |
| Address | `192.168.4.85`, from the DNS record. Confirm it with `hostname -I` |
| System | Ubuntu 24.04, 6 CPU cores, 8 GB memory, 86 GB free disk |
| Domain | `crvs-uat.sig.gov.sb` |
| Issuer | `did:web:issuer.crvs-uat.sig.gov.sb` |
| Folder | `/opt/crvs/sig-crvs-uat`, owner `crvs` |

## 3. Decisions

| Decision | Reason |
|---|---|
| Use our own Docker Compose package and script (`uat.sh`) | One server, and one set of commands to install, check, back up and restore |
| The server is the issuer | Credentials do not depend on another computer |
| Install completely offline | The firewall stops HTTPS from the server to the internet |
| Keep copies of the public W3C files on the server | The issuer and the verifier need them for each signature. Without copies, they must reach `www.w3.org` and `w3id.org` |
| Use `10.250.220.0` to `10.250.239.255` for containers | The standard Docker addresses are in use on the office network |
| Start with a test certificate | The trial can start before the real certificate is available |

## 4. Container addresses

| Use | Range |
|---|---|
| Docker's own network (`docker0`) | `10.250.220.0/24` |
| CRVS and other container networks | `10.250.224.0/20`, in parts of 256 addresses. CRVS gets the first free part, normally `10.250.224.0/24` |
| Not used by Docker, but reserve it with the rest | `10.250.221.0` to `10.250.223.255` |

**Check on 16 December 2026, from an office computer:** none of the 5,120 addresses answered a ping, and the
80 addresses that we looked up have no DNS name. A firewall can hide devices from this check, so only the
network team can confirm that the range is free.

## 5. Problems and solutions

| Problem | Cause | Solution |
|---|---|---|
| The server could not download Docker or the images | The firewall resets HTTPS connections. DNS works | The offline package has all images, the Docker files and the W3C files |
| A second marriage with the same return number in small letters was registered | A new server compares capital and small letters exactly | Corrected in version 0.9.1, with new tests |
| SSH stopped during the installation | Docker took `172.17.0.0/16`. The office Wi-Fi uses `172.17.200.0/24`, so the server sent its answers into Docker | New container addresses (section 4). From version 0.9.3, the installer sets them before Docker starts |

## 6. Next steps

### Step 1. Recover the connection

On the console of the server (not through SSH):

```bash
sudo systemctl stop docker.socket docker
sudo ip link delete docker0
```

Do not restart the server before step 2 is done. Docker would start with the old addresses again.

### Step 2. Set the container addresses

```bash
sudo mkdir -p /etc/docker
sudo tee /etc/docker/daemon.json > /dev/null <<'EOF'
{
  "bip": "10.250.220.1/24",
  "default-address-pools": [ { "base": "10.250.224.0/20", "size": 24 } ]
}
EOF
sudo dpkg --configure -a
sudo /opt/crvs/sig-crvs-uat/install-server.sh
```

### Step 3. Check the addresses

```bash
ip -4 route
```

The `docker0` line must show `10.250.220.0/24`, and no line may show `172.`.

### Step 4. Deploy

```bash
sudo -iu crvs
cd /opt/crvs/sig-crvs-uat
./uat.sh init            # makes the settings file
./uat.sh init            # makes the passwords and the keys
./uat.sh make-test-ca    # makes a test certificate
./uat.sh start
./uat.sh status          # all lines must show OK
./uat.sh check-issuer    # 4 lines must show OK
```

### Step 5. After the first start

1. Restart the server, wait 5 minutes, and run `./uat.sh status` again.
2. Open `https://login.crvs-uat.sig.gov.sb` on a staff computer and log in (DEPLOY.md, section 7).
3. Make the first backup, and copy it to a different, safe computer.

## 7. Requests to other teams

| Team | Request |
|---|---|
| Network | Confirm and reserve `10.250.220.0` to `10.250.239.255` |
| Network | Add the DNS record `*.crvs-uat.sig.gov.sb`, pointing to the server |
| Network | Permit ports 80 and 443 to the server from the office network only |
| Server | Increase the memory from 8 GB to 16 GB |
| Server | Supply Ubuntu and Docker security updates, for example from an internal update server |
| Certificate owner | Supply a public certificate for `*.crvs-uat.sig.gov.sb`. A certificate for `*.sig.gov.sb` does not work |

## 8. Package versions

| Version | Change | Use |
|---|---|---|
| 0.9.0 | First package. It downloads the images | Do not use. It has the marriage defect |
| 0.9.1 | Marriage correction. It downloads the images | Only for a server with internet access |
| 0.9.2 | Complete offline package | On the UAT server now. Set the addresses first (section 6, step 2) |
| 0.9.3 | The installer sets the container addresses before Docker starts | For each new installation |

The package files are too large for git. They are in `deploy/uat/dist/` on the build computer. Each one has a
`.sha256` file to check the copy. To build a package again, run `python3 deploy/uat/build-package.py`.

| File | SHA-256 |
|---|---|
| `sig-crvs-uat-0.9.2-offline.tar` | `37db2c74e8e754670cbf51f37898b7e2ab181e7ace340143c5afcdb49aa6969f` |
| `sig-crvs-uat-0.9.3-offline.tar` | `70dd34999c655ee55e65b89c7688d9255dcec0a1831c8f569e31e576bd5da534` |

## 9. Tests before the deployment

We tested on a clean Ubuntu 24.04 container with no internet access, on the build computer.

| Test | 0.9.2 | 0.9.3 |
|---|---|---|
| Install Docker from the package | Passed | Passed |
| Start: 24 of 24 services, all status checks | Passed | Passed |
| Issue a credential, verify it, and refuse a changed copy | Passed | Passed |
| Pilot tests | 321 passed, 1 expected failure, 7 known gaps | Not run again |
| Restart, with the same data and issuer key | Passed | Not run again |
| Backup, delete and restore, with the same data and issuer key | Passed | Not run again |
| Container addresses in the new range | Not applicable | Passed |

The expected failure is smoke test check 8. It compares the settings with the demo, and the UAT settings are
different. Version 0.9.3 changes only the address settings and the guide, so we did not run all tests again.

**Not tested yet:** the real server, a real restart of that server, the web pages in a browser without
internet access, and phones with the SI Wallet.

## 10. Known limits

- Two-factor login is off: the code is always `000000`.
- The system sends no email or SMS.
- MOSIP and eSignet are test services. The "Authenticate" button on the forms does not work.
- The SI Wallet and the nurse app need a new build for this domain. The SI Wallet also needs the public
  certificate.
- The server accepts a second request for a free birth certificate, although the web app hides it.

**Do not use this server for real records.** DEPLOY.md, section 11, has the complete list.

## 11. Record of events

| Date | Event |
|---|---|
| 15 December 2026 | Packages 0.9.0 and 0.9.1 made |
| 16 December 2026 | 0.9.1 tested. Server checked: no HTTPS to the internet, 8 GB memory, no Docker |
| 16 December 2026 | Offline package 0.9.2 made, tested and copied to the server |
| 16 December 2026 | Docker installation started. SSH stopped because of the address conflict |
| 16 December 2026 | New address range chosen and checked. Package 0.9.3 made and tested |
