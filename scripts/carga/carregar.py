"""Carrega dados/usuarios.yml e dados/academico.yml nas APIs dos serviços C#.

Ordem: usuários (Serviço de Usuários), depois disciplinas, turmas e a situação acadêmica
dos alunos (Serviço Acadêmico). Tudo vai por PUT, que cria na primeira vez e atualiza
nas seguintes, então rodar de novo não duplica nada.

No Docker (é o que o ./scripts/subir.ps1 faz):
    docker compose --profile carga run --rm carga

Fora do Docker, com Python 3 e PyYAML, a partir da raiz do repositório:
    ADMIN_API_TOKEN=<do .env> python scripts/carga/carregar.py

Variáveis de ambiente:
    ADMIN_API_TOKEN    obrigatória; vai no cabeçalho X-Admin-Token
    USUARIOS_API_URL   padrão http://localhost:5081
    ACADEMICO_API_URL  padrão http://localhost:5080
    DADOS_DIR          padrão <raiz do repositório>/dados
    ESPERA_SEGUNDOS    quanto esperar as APIs ficarem no ar; padrão 120
"""

import json
import os
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

import yaml

DIAS = {
    "segunda": "Monday", "segunda-feira": "Monday",
    "terca": "Tuesday", "terça": "Tuesday", "terca-feira": "Tuesday", "terça-feira": "Tuesday",
    "quarta": "Wednesday", "quarta-feira": "Wednesday",
    "quinta": "Thursday", "quinta-feira": "Thursday",
    "sexta": "Friday", "sexta-feira": "Friday",
    "sabado": "Saturday", "sábado": "Saturday",
    "domingo": "Sunday",
}
DIAS_EM_INGLES = {"monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"}


class ErroDeDados(Exception):
    """Problema no YAML: o script para antes de chamar a API com dados errados."""


class Api:
    def __init__(self, nome, base, token):
        self.nome = nome
        self.base = base.rstrip("/")
        self.token = token

    def no_ar(self):
        try:
            with urllib.request.urlopen(self.base + "/health", timeout=3) as resposta:
                return resposta.status == 200
        except OSError:
            return False

    def put(self, caminho, corpo):
        """Devolve (status HTTP, corpo da resposta já decodificado)."""
        requisicao = urllib.request.Request(
            self.base + caminho,
            data=json.dumps(corpo).encode("utf-8"),
            method="PUT",
            headers={"Content-Type": "application/json", "X-Admin-Token": self.token},
        )

        try:
            with urllib.request.urlopen(requisicao, timeout=15) as resposta:
                return resposta.status, ler_json(resposta.read())
        except urllib.error.HTTPError as erro:
            return erro.code, ler_json(erro.read())


def ler_json(bruto):
    try:
        return json.loads(bruto) if bruto else None
    except ValueError:
        return bruto.decode("utf-8", "replace")


def mensagem_de_erro(corpo):
    """A API devolve {"mensagem"} nos erros de regra e ProblemDetails nos de formato."""
    if isinstance(corpo, dict):
        if corpo.get("mensagem"):
            return corpo["mensagem"]

        detalhes = [f"{campo}: {'; '.join(erros)}" for campo, erros in (corpo.get("errors") or {}).items()]

        return " | ".join(detalhes) or corpo.get("title") or json.dumps(corpo, ensure_ascii=False)

    return str(corpo)


class Relatorio:
    def __init__(self):
        self.contagem = {"criado": 0, "atualizado": 0, "erro": 0}

    def registrar(self, descricao, status, corpo):
        if status == 201:
            situacao, texto = "criado", "criado"
        elif status == 200:
            situacao, texto = "atualizado", "atualizado"
        else:
            situacao, texto = "erro", f"ERRO {status}: {mensagem_de_erro(corpo)}"

        self.contagem[situacao] += 1
        print(f"  {descricao:<34} {texto}", flush=True)

    @property
    def falhou(self):
        return self.contagem["erro"] > 0


def texto(item, campo, onde, obrigatorio=True):
    valor = item.get(campo)

    if valor is None or str(valor).strip() == "":
        if obrigatorio:
            raise ErroDeDados(f"{onde}: falta o campo '{campo}'")

        return None

    return str(valor).strip()


def hora(valor, onde):
    # Sem aspas, o YAML 1.1 lê 18:00 como o número 1080 (base 60). Aceita os dois.
    if valor is None:
        return None

    if isinstance(valor, int):
        return f"{valor // 60:02d}:{valor % 60:02d}"

    if isinstance(valor, str):
        return valor.strip()

    raise ErroDeDados(f"{onde}: horário inválido {valor!r}; use \"HH:mm\"")


def dia_da_semana(valor, onde):
    if valor is None:
        return None

    chave = str(valor).strip().lower()

    if chave in DIAS:
        return DIAS[chave]

    if chave in DIAS_EM_INGLES:
        return chave.capitalize()

    raise ErroDeDados(f"{onde}: dia inválido {valor!r}; use segunda, terça, quarta, quinta, sexta, sábado ou domingo")


def lista(item, campo, onde):
    valor = item.get(campo) or []

    if not isinstance(valor, list):
        raise ErroDeDados(f"{onde}: '{campo}' precisa ser uma lista, como [CCP0021, MAT0030]")

    return [str(v).strip() for v in valor]


def ler_yaml(arquivo):
    with open(arquivo, encoding="utf-8") as entrada:
        conteudo = yaml.safe_load(entrada) or {}

    if not isinstance(conteudo, dict):
        raise ErroDeDados(f"{arquivo.name}: o arquivo precisa ser um mapa (chave: valor) no nível de cima")

    return conteudo


def carregar_usuarios(api, arquivo, relatorio):
    usuarios = ler_yaml(arquivo).get("usuarios") or []
    print(f"\n{arquivo.name}: {len(usuarios)} usuário(s) -> {api.base}", flush=True)

    for indice, item in enumerate(usuarios, start=1):
        onde = f"{arquivo.name}, usuário {indice}"
        matricula = texto(item, "matricula", onde)
        corpo = {
            "usuario": texto(item, "usuario", onde, obrigatorio=False) or matricula,
            "senha": texto(item, "senha", onde),
            "email": texto(item, "email", onde),
            "nome": texto(item, "nome", onde, obrigatorio=False),
            "curso": texto(item, "curso", onde, obrigatorio=False),
        }
        status, resposta = api.put(f"/api/usuarios/{urllib.parse.quote(matricula)}", corpo)
        relatorio.registrar(f"usuário {matricula} ({corpo['usuario']})", status, resposta)


def carregar_academico(api, arquivo, relatorio):
    dados = ler_yaml(arquivo)
    semestre_padrao = texto(dados, "semestre", arquivo.name, obrigatorio=False)
    disciplinas = dados.get("disciplinas") or []
    alunos = dados.get("alunos") or []
    print(f"\n{arquivo.name}: {len(disciplinas)} disciplina(s), {len(alunos)} aluno(s) -> {api.base}", flush=True)

    # Disciplinas antes das turmas: a turma exige que a disciplina exista.
    for indice, item in enumerate(disciplinas, start=1):
        onde = f"{arquivo.name}, disciplina {indice}"
        codigo = texto(item, "codigo", onde)
        corpo = {
            "nome": texto(item, "nome", onde),
            "creditos": item.get("creditos"),
            "area": texto(item, "area", onde),
            "preRequisitos": lista(item, "preRequisitos", onde),
        }
        status, resposta = api.put(f"/api/disciplinas/{urllib.parse.quote(codigo)}", corpo)
        relatorio.registrar(f"disciplina {codigo}", status, resposta)

    for item in disciplinas:
        codigo = str(item["codigo"]).strip()

        for indice, turma in enumerate(item.get("turmas") or [], start=1):
            onde = f"{arquivo.name}, {codigo}, turma {indice}"
            letra = texto(turma, "turma", onde)
            semestre = texto(turma, "semestre", onde, obrigatorio=False) or semestre_padrao

            if not semestre:
                raise ErroDeDados(f"{onde}: sem semestre; defina 'semestre' no topo do arquivo ou na turma")

            corpo = {
                "semestre": semestre,
                "diaSemana": dia_da_semana(turma.get("dia"), onde),
                "horaInicio": hora(turma.get("inicio"), onde),
                "horaFim": hora(turma.get("fim"), onde),
                "vagas": turma.get("vagas"),
                "ocupadas": turma.get("ocupadas", 0),
            }
            caminho = f"/api/turmas/{urllib.parse.quote(codigo)}/{urllib.parse.quote(letra)}"
            status, resposta = api.put(caminho, corpo)
            relatorio.registrar(f"turma {codigo} {letra} ({semestre})", status, resposta)

    for indice, item in enumerate(alunos, start=1):
        onde = f"{arquivo.name}, aluno {indice}"
        matricula = texto(item, "matricula", onde)
        corpo = {
            "pendenciaFinanceira": bool(item.get("pendenciaFinanceira", False)),
            "historico": lista(item, "historico", onde),
        }
        status, resposta = api.put(f"/api/alunos/{urllib.parse.quote(matricula)}", corpo)
        relatorio.registrar(f"aluno {matricula}", status, resposta)


def esperar(apis, limite):
    prazo = time.monotonic() + limite
    pendentes = list(apis)

    while pendentes:
        pendentes = [api for api in pendentes if not api.no_ar()]

        if not pendentes:
            return

        if time.monotonic() > prazo:
            nomes = ", ".join(f"{api.nome} ({api.base})" for api in pendentes)
            raise SystemExit(f"As APIs não responderam em {limite}s: {nomes}")

        time.sleep(2)


def main():
    token = os.environ.get("ADMIN_API_TOKEN", "")

    if not token:
        raise SystemExit("Defina ADMIN_API_TOKEN (o mesmo do .env).")

    pasta = Path(os.environ.get("DADOS_DIR") or Path(__file__).resolve().parents[2] / "dados")
    arquivo_usuarios = pasta / "usuarios.yml"
    arquivo_academico = pasta / "academico.yml"

    for arquivo in (arquivo_usuarios, arquivo_academico):
        if not arquivo.is_file():
            raise SystemExit(f"Arquivo não encontrado: {arquivo}")

    usuarios = Api("Serviço de Usuários", os.environ.get("USUARIOS_API_URL", "http://localhost:5081"), token)
    academico = Api("Serviço Acadêmico", os.environ.get("ACADEMICO_API_URL", "http://localhost:5080"), token)

    print("Esperando as APIs...", flush=True)
    esperar([usuarios, academico], int(os.environ.get("ESPERA_SEGUNDOS", "120")))

    relatorio = Relatorio()

    try:
        # Usuários primeiro: a situação acadêmica do aluno exige que ele exista lá.
        carregar_usuarios(usuarios, arquivo_usuarios, relatorio)
        carregar_academico(academico, arquivo_academico, relatorio)
    except ErroDeDados as erro:
        raise SystemExit(f"\nDados inválidos: {erro}") from None
    except yaml.YAMLError as erro:
        raise SystemExit(f"\nYAML inválido: {erro}") from None

    contagem = relatorio.contagem
    print(
        f"\nCarga concluída: {contagem['criado']} criado(s), {contagem['atualizado']} atualizado(s), "
        f"{contagem['erro']} erro(s).",
        flush=True,
    )

    return 1 if relatorio.falhou else 0


if __name__ == "__main__":
    sys.exit(main())
