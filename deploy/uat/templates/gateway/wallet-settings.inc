# SIG Trust Wallet settings.
location ~ ^/v1/mimoto/(allProperties|issuers|verifiers)$ {
    default_type application/json;
    add_header Cache-Control "no-cache" always;
    alias /usr/share/nginx/wallet-config/$1.json;
}
