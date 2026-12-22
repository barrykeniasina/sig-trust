# Copies backups to a Windows file share (./uat.sh backup-upload). The server has no SMB tools and
# no internet, so smbclient comes in this small image. It runs only for a moment, never as a service.
FROM alpine:3.20
RUN apk add --no-cache samba-client tzdata && smbclient --version
USER nobody
ENTRYPOINT ["smbclient"]
