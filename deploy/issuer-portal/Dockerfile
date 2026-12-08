FROM python:3.12-slim
RUN useradd --system --uid 10001 portal && mkdir -p /data && chown portal /data
WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir --root-user-action=ignore -r requirements.txt
COPY app.py ./
COPY templates templates
COPY static static
USER portal
ENV PYTHONUNBUFFERED=1 SCRIPT_NAME=/issuer
EXPOSE 8000
HEALTHCHECK --interval=10s --timeout=3s CMD python -c "import urllib.request;urllib.request.urlopen('http://127.0.0.1:8000/issuer/healthz')"
CMD ["gunicorn", "--bind", "0.0.0.0:8000", "--workers", "2", "--access-logfile", "-", "app:app"]
