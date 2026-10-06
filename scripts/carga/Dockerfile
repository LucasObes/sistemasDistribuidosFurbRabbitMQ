# Imagem do script de carga: lê dados/*.yml e chama as APIs dos serviços C#.
FROM python:3.13-slim

WORKDIR /app

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

COPY carregar.py .

USER nobody

ENTRYPOINT ["python", "-u", "carregar.py"]
