# SIG TAMS: API (FastCGI to Laravel) and web app.
location = / { return 302 /attendance/; }
location = /attendance { return 301 /attendance/; }
# "Get SIG Identity" (1.1.23): a short address for posters and QR codes.
location = /get { return 302 /attendance/get; }
include /etc/nginx/conf.d/attendance-api.inc;
location /attendance/ {
    set $attendance_web attendance-web:8000;
    proxy_pass http://$attendance_web;
    add_header Content-Security-Policy "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'" always;
    add_header X-Content-Type-Options nosniff always;
    add_header Referrer-Policy no-referrer always;
}
