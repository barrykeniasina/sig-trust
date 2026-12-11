# Build with the compose file: it supplies the "core" context (apps/kiosk-app/src, for
# face-core.ts, shared with the tablet app) and the "models" context (.local/face-models/out,
# made by scripts/fetch-face-models.sh).
FROM node:22.13.1-bookworm-slim
WORKDIR /app
COPY package.json ./
RUN npm install --omit=dev --no-audit --no-fund && npm cache clean --force
COPY server.ts ./
COPY --from=core face-core.ts ./
COPY --from=models yunet.onnx sface.onnx /models/
ENV ORT_DISABLE_TELEMETRY=1
USER node
EXPOSE 8080
HEALTHCHECK --interval=15s --timeout=3s --retries=5 CMD node -e "fetch('http://127.0.0.1:8080/healthz').then(r=>process.exit(r.ok?0:1),()=>process.exit(1))"
CMD ["node", "--experimental-strip-types", "--no-warnings", "server.ts"]
