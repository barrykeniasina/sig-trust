# Deploy SIG Digital Trust on the UAT server

This package installs SIG TIME (attendance and leave), the wallet credential issuer (Inji Certify) and the
verifier (Inji Verify) on one Ubuntu server in the government network. The server makes its own passwords
and keys. It downloads nothing: all program images come with the package.

**Use made-up data only**, until the use of real staff data (names, photos, leave documents) is approved.

## 1. What you need

| Item | Value |
|---|---|
| Server | Ubuntu 24.04, x86-64, 4 CPU cores or more. Not the OpenCRVS UAT server: both use ports 80 and 443 |
| Memory | 16 GB |
| Disk | 100 GB free |
| Ports in | 443 and 80 from the government network. 22 (SSH) for administrators only |
| Internet access | Only to install Docker. Later only for Microsoft sign-in, email or calendar (`login.microsoftonline.com`, `graph.microsoft.com`) |
| Clock | Correct time (NTP). Sign-in codes and credentials fail when the clock is wrong |

## 2. Names (DNS)

Ask the DNS administrator for three names that point to the internal address of the server:

| Example | Use | Who opens it |
|---|---|---|
| `sigtime-uat.gov.sb` | SIG TIME | Staff computers, kiosk tablets |
| `trust-issuer-uat.gov.sb` | Issuer | Staff phones (wallet) |
| `trust-verify-uat.gov.sb` | Verifier | Staff phones (wallet) |

- The wildcard `*.gov.sb` covers **one level only**: `sigtime-uat.gov.sb` is correct, `sigtime.uat.gov.sb` is not.
- **The issuer and verifier names are permanent.** They are in every credential and in the wallet app. If they
  change, everybody needs a new credential and a new app.
- Phones and tablets must use the government DNS (Wi-Fi). On mobile data these names do not work.

## 3. Certificate

Put these files in the folder `certs/` (step 6):

| File | Content |
|---|---|
| `certs/server.crt` | The wildcard certificate, **then the intermediate certificates** (PEM) |
| `certs/server.key` | Its private key (PEM, no password) |
| `certs/ca.crt` | Only when the certificate comes from an internal CA: the certificate of that CA |

- The certificate must come from a **public** certificate authority. Android apps (the wallet and the kiosk) do
  not accept an internal CA.
- The key of a wildcard protects all of `*.gov.sb`. Keep it only on this server, and limit who can log in. A
  separate certificate for the three names is safer.

## 4. Install Docker

```bash
sudo apt-get update && sudo apt-get install -y ca-certificates curl openssl
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
echo "deb [arch=amd64 signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" | sudo tee /etc/apt/sources.list.d/docker.list
sudo apt-get update
sudo apt-get install -y docker-ce docker-ce-cli containerd.io docker-compose-plugin
sudo systemctl enable --now docker
sudo adduser --disabled-password --gecos "" sigtrust
sudo usermod -aG docker sigtrust          # this group has full control of the server
sudo install -d -o sigtrust -g sigtrust -m 750 /opt/sigtrust
```

## 5. Copy the package

```bash
scp sig-trust-uat-1.0.0.tar.gz* sig-trust-uat-images-1.0.0.tar.gz* <user>@<server>:/tmp/
```

On the server:

```bash
cd /tmp && sha256sum -c sig-trust-uat-1.0.0.tar.gz.sha256 sig-trust-uat-images-1.0.0.tar.gz.sha256   # must show: OK
sudo -u sigtrust tar -xzf sig-trust-uat-1.0.0.tar.gz -C /opt/sigtrust
sudo install -o sigtrust -g sigtrust -m 640 sig-trust-uat-images-1.0.0.tar.gz* /opt/sigtrust/sig-trust-uat/
sudo -iu sigtrust
cd /opt/sigtrust/sig-trust-uat
```

Do all the next steps as the user `sigtrust`, in this folder.

## 6. Install

```bash
./uat.sh init        # makes uat.env
nano uat.env         # set the three names
./uat.sh init        # makes the passwords and keys
# copy the certificate files to certs/ (section 3)
./uat.sh start       # the first start takes some minutes
./uat.sh users       # the first accounts and passwords
```

If a step fails, correct the cause and run `./uat.sh start` again. It continues safely.

No certificate yet? `./uat.sh make-test-ca` makes a test certificate. Computers can use it when they trust
`certs/ca.crt`; phones and tablets cannot. Delete `certs/*` before you add the real one.

## 7. Check

`./uat.sh status` must show OK on all lines. Then, from a staff computer:

| Step | Expected result |
|---|---|
| Open `https://sigtime-uat.gov.sb` | The sign-in page, with no certificate warning |
| Sign in as `officer1` and request leave | The request is waiting for the supervisor |
| Sign in as `supervisor1`, then `hr1`, and approve it | The leave is approved, and the balance of `officer1` is lower |
| As `admin`: Administration → Kiosk terminals → register a terminal | A QR code to set up the tablet |
| As `hr1`: People & credentials → Issue credential for Example Officer One | A QR code and a transaction code for the wallet |
| Restart the server (`sudo reboot`), wait 5 minutes, then `./uat.sh status` | All lines show OK |

**Tablet:** install `SIG-Kiosk-<version>.apk` and scan the QR code of the terminal.

**Phones:** install the **UAT** wallet, `SIG-Trust-Wallet-<version>-uat.apk`. The development wallet does not
work here, because the issuer name is built into the app.

## 8. Issuing credentials

HR officers issue credentials in SIG TIME with their own accounts (People & credentials), so the audit log shows
who did it. The separate issuer portal has one shared login and is only on the server itself. If you need it, use
an SSH tunnel, then open `https://localhost:9443/issuer/` (the browser warns about the name: this is normal):

```bash
ssh -L 9443:127.0.0.1:9443 <user>@<server>
```

## 9. Firewall

Docker opens its ports before the `ufw` rules, so `ufw` does not protect ports 80 and 443. Limit them in the
network firewall: permit them from the government network only, and refuse all access from the internet.

## 10. Daily work

| Task | Command |
|---|---|
| Check the system | `./uat.sh status` |
| See the log of one part | `./uat.sh logs attendance-api` |
| Stop, and start again | `./uat.sh stop`, then `./uat.sh start` |
| Change a setting or the certificate | Change `uat.env` or `certs/`, then `./uat.sh start` |
| Change the employee file | Change `runtime/registry/employees.csv`, then `./uat.sh sync` |
| Backup | `./uat.sh backup` |
| Restore | `./uat.sh restore backups/<name>` |
| Delete everything | `./uat.sh reset` |

**Backup:** the system stops for a short time. The backup has all records **and all keys**; without the keys,
stored photos cannot be read and issued credentials stop working. Copy it to another place. The script does not
delete old backups. For a backup each night at 01:00, and Entra ID and Outlook updates each hour, run
`crontab -e` as `sigtrust`:

```
0 1 * * * cd /opt/sigtrust/sig-trust-uat && ./uat.sh backup >> backups/backup.log 2>&1
30 * * * * cd /opt/sigtrust/sig-trust-uat && ./uat.sh sync >> backups/sync.log 2>&1
```

**Update:** make a backup, extract the new package over the old one, copy the new images file, then run
`./uat.sh start`. `uat.env`, `certs/`, `runtime/` and `backups/` stay as they are.

## 11. If something goes wrong

| Problem | Solution |
|---|---|
| `Docker does not answer` | Log out and in again after `usermod`, or run `sudo systemctl start docker` |
| `The certificate is not valid for ...` | Use a name directly under `gov.sb`, or ask for a certificate with the three names |
| `The certificate chain is not complete` | Add the intermediate certificates to `certs/server.crt` |
| Port 80 or 443 is in use | Find the other web server with `sudo ss -ltnp` and stop it |
| Status is OK, but a staff computer cannot open the page | Check DNS (section 2) and the network firewall. Does the computer have an address `192.168.250.x`? Then change `DOCKER_SUBNET` in `uat.env` |
| The wallet cannot add the credential | Is the phone on the government Wi-Fi? Is it the UAT wallet? Offers work once, for a few minutes: make a new one |
| A part does not start | `./uat.sh logs <part>`. The parts are in `compose.yaml` |

## 12. Limits of this version

| Limit | Meaning |
|---|---|
| Wallet credentials cannot be revoked | SIG TIME checks at each clock-in that the person is still employed. Another verifier does not know |
| No second factor for local accounts | Use Microsoft sign-in for that |
| SQL Server Developer edition | Free for tests only. Production needs a licence or another edition |
