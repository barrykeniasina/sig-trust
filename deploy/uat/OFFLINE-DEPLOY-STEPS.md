# SIG Digital Trust UAT: offline deployment, step by step

The build laptop has internet and makes everything. The UAT server (`sig-icttimeapp1`, `192.168.4.87`) has
no internet: it gets one file with the app, all Docker images and Docker itself.
Details and background: `SIG-TRUST-UAT.md`.

| Where | Who |
|---|---|
| Part A | Build laptop (WSL), with internet |
| Part B | Copy: laptop to server |
| Parts C to F | Server, in PuTTY |
| Part G | Laptop and phones/tablets |

---

## A. Build the package on the laptop (with internet)

Skip Part A if `deploy/uat/dist/sig-trust-uat-1.1.1-offline.tar` exists and nothing changed in the code.

```bash
cd ~/Projects/opencrvs-core-develop/sig-digital-trust
docker info > /dev/null && echo "Docker OK"        # Docker must run
ls .local/face-models/out                          # the face models must be here
nano deploy/uat/VERSION                            # a new number for each new package, for example 1.1.2
python3 deploy/uat/build-package.py                # 10 to 20 minutes
```

The result, in `deploy/uat/dist/`:

```
sig-trust-uat-<version>-offline.tar          about 2.5 GB: app, 11 images, Docker for Ubuntu 24.04
sig-trust-uat-<version>-offline.tar.sha256   checksum
```

The build stops by itself if it finds a password, key or test address of the laptop.

## B. Copy the file to the server

**From WSL** (laptop on the MoF network, wired or VPN; the office Wi-Fi 172.17.200.x cannot reach the server):

```bash
cd ~/Projects/opencrvs-core-develop/sig-digital-trust/deploy/uat/dist
rsync -P sig-trust-uat-1.1.1-offline.tar sig-trust-uat-1.1.1-offline.tar.sha256 timetrack@192.168.4.87:/var/tmp/
```

If the copy stops, run the same command again: it continues.

**Or from Windows with WinSCP:** open `\\wsl$\Ubuntu\home\admbkeni\Projects\opencrvs-core-develop\sig-digital-trust\deploy\uat\dist\`
and copy the two files to `/var/tmp/` on `192.168.4.87` (user `timetrack`). A USB disk works too.

## C. Install Docker on the server (PuTTY, as `timetrack`)

```bash
cd /var/tmp && sha256sum -c sig-trust-uat-1.1.1-offline.tar.sha256          # must show: OK
sudo mkdir -p /opt/sigtrust
sudo tar -xf sig-trust-uat-1.1.1-offline.tar -C /opt/sigtrust
sudo /opt/sigtrust/sig-trust-uat/install-server.sh
```

All lines must show `OK`, including `docker0 uses 10.250.220.1/24` and `User sigtrust`.

- Do **not** install `docker.io` from Ubuntu, even when Ubuntu suggests it.
- If SSH stops when Docker starts: on the console, `sudo systemctl stop docker.socket docker` and
  `sudo ip link delete docker0`, then tell the developer.

## D. Start the system (PuTTY, as `sigtrust`)

```bash
sudo -iu sigtrust
cd /opt/sigtrust/sig-trust-uat
./uat.sh init                                            # makes uat.env
sed -i 's/^DOMAIN=.*/DOMAIN=uat.sig.gov.sb/' uat.env     # the names: workforce-uat (sigtams-uat before 1.1.28), issuer-uat, verify-uat
./uat.sh init                                            # makes the passwords and keys
```

Certificate: do **one** of these.

- **Real certificate** (`*.sig.gov.sb`): see Part E, then continue here.
- **Test certificate for now** (browsers warn; phone and tablet apps do not connect):

  ```bash
  ./uat.sh make-test-ca
  ```

Then:

```bash
./uat.sh start          # first time: 5 to 10 minutes to load the images
./uat.sh status         # all lines OK
./uat.sh users          # the first accounts and passwords: keep them safe, do not send them in chat
```

The end of `start` must say: `All checks passed. Open https://workforce-uat.sig.gov.sb`.

## E. The real certificate

1. Get from the certificate owner (with their approval): the `*.sig.gov.sb` certificate, its intermediate
   certificates, and the private key. Copy them with WinSCP to `/home/timetrack/`, never by e-mail or chat.
2. In PuTTY, as `timetrack`:

   ```bash
   D=/opt/sigtrust/sig-trust-uat/certs
   cat star_sig_gov_sb.crt intermediate.crt | sudo tee $D/server.crt > /dev/null   # use your file names; the server certificate first
   sudo cp star_sig_gov_sb.key $D/server.key
   sudo rm -f $D/ca.crt $D/ca.key                                                  # only if you used a test certificate before
   sudo chown sigtrust:sigtrust $D/server.*; sudo chmod 600 $D/server.key
   shred -u star_sig_gov_sb.key                                                    # remove your copy of the key
   ```

3. As `sigtrust`: `./uat.sh start`. It checks the names, the key and the chain before it uses them.

## F. Check from a staff computer

| Step | Expected |
|---|---|
| Open `https://workforce-uat.sig.gov.sb` | Sign-in page, no certificate warning |
| Sign in as `officer1`, request leave; `supervisor1` then `hr1` approve | Leave approved |
| Open `https://issuer-uat.sig.gov.sb/.well-known/did.json` | `"id": "did:web:issuer-uat.sig.gov.sb"` |
| Open `https://verify-uat.sig.gov.sb` | The verifier page |
| `sudo reboot`, wait 5 minutes, `./uat.sh status` as `sigtrust` | All OK |

If the server works but a computer cannot open the pages: check that the computer uses the MoF DNS, and that
the network firewall permits ports 80 and 443 to `192.168.4.87` from its network.

Then: `./uat.sh backup` as `sigtrust`, and copy the folder in `backups/` to a safe place (not this server).
Delete `/var/tmp/sig-trust-uat-1.1.1-offline.tar` to free disk, but keep a copy on the laptop.

## G. The apps (built on the laptop, with internet)

**Kiosk tablet:** use `dist/SIG-Kiosk-0.2.0.apk` (no rebuild needed: the tablet gets the server address from the
QR code). In SIG TAMS as `admin`: Administration, Kiosk terminals, register a terminal, then scan its QR code on
the tablet. Needs the real certificate.

**Wallet for phones** (build once, after the names are final):

```bash
cd ~/Projects/opencrvs-core-develop/sig-digital-trust
WALLET_ENV=uat SIG_ISSUER_URL=https://issuer-uat.sig.gov.sb \
  SIG_VERIFY_DID=did:web:verify-uat.sig.gov.sb:v1:verify scripts/build-wallet-apk.sh
```

Result: `dist/SIG-Identity-<version>-uat.apk`. Install it on the phones (USB or a shared folder; allow
"Install unknown apps"). Phones must be on the office Wi-Fi with the MoF DNS.
Keep `.local/wallet-signing/` and `.local/kiosk-signing/`: Android installs updates only with the same key.

## Later: a new version

1. Laptop: change the code, raise `deploy/uat/VERSION`, run Part A, copy the new file (Part B).
2. Server, as `sigtrust`:

   ```bash
   cd /opt/sigtrust/sig-trust-uat
   ./uat.sh backup
   ```

   Wait for `OK`, then (the file is `-update.tar` for an update, `-offline.tar` for everything):

   ```bash
   tar -xf /var/tmp/sig-trust-uat-<new version>-update.tar -C /opt/sigtrust
   ./uat.sh start
   ```

   An update package is built with `python3 deploy/uat/build-package.py --update-from <version on the server>`:
   it has only the images that changed.

`uat.env`, `certs/`, `runtime/` and `backups/` stay as they are. Never change `DOMAIN` after the first start.
