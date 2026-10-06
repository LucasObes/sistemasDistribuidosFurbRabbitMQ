using MatriculaService.Catalogo;
using MatriculaService.Dominio;
using Microsoft.Data.Sqlite;
using Microsoft.EntityFrameworkCore;

namespace MatriculaService.Dados;

/// <summary>
/// Cria o banco SQLite na primeira subida e carrega o catálogo de demonstração. Nas
/// subidas seguintes o banco já existe (volume) e só o cache do Redis é reconstruído.
///
/// Este serviço é o dono do catálogo: o Portal busca disciplinas, turmas e vagas pela
/// API e só deixa o aluno escolher o que existe aqui.
/// </summary>
public sealed class DadosIniciais(
    IServiceProvider provedor,
    CatalogoAcademico catalogo,
    ILogger<DadosIniciais> logger) : IHostedService
{
    public const string Semestre = "2026/2";

    public async Task StartAsync(CancellationToken cancellationToken)
    {
        using var escopo = provedor.CreateScope();
        var db = escopo.ServiceProvider.GetRequiredService<AcademicoDbContext>();

        CriarPastaDoBanco(db.Database.GetConnectionString());

        // Sem migrations: o esquema nasce do modelo. Mudou uma entidade? Apague o volume
        // (docker compose down -v) para o banco ser recriado.
        await db.Database.EnsureCreatedAsync(cancellationToken);

        // WAL deixa a API ler enquanto o consumidor grava uma matrícula.
        await db.Database.ExecuteSqlRawAsync("PRAGMA journal_mode=WAL;", cancellationToken);

        if (!await db.Alunos.AnyAsync(cancellationToken))
        {
            Carregar(db);
            await db.SaveChangesAsync(cancellationToken);

            logger.LogInformation(
                "Banco SQLite criado: {Alunos} alunos, {Disciplinas} disciplinas e {Turmas} turmas do semestre {Semestre}",
                await db.Alunos.CountAsync(cancellationToken),
                await db.Disciplinas.CountAsync(cancellationToken),
                await db.Turmas.CountAsync(cancellationToken),
                Semestre);
        }
        else
        {
            logger.LogInformation(
                "Banco SQLite existente: {Matriculas} matrículas e {Protocolos} protocolos processados",
                await db.Matriculas.CountAsync(cancellationToken),
                await db.ProtocolosProcessados.CountAsync(cancellationToken));
        }

        await catalogo.RecarregarAsync(cancellationToken);
    }

    public Task StopAsync(CancellationToken cancellationToken) => Task.CompletedTask;

    private static void CriarPastaDoBanco(string? conexao)
    {
        var arquivo = new SqliteConnectionStringBuilder(conexao).DataSource;

        if (string.IsNullOrEmpty(arquivo) || arquivo == ":memory:") return;

        var pasta = Path.GetDirectoryName(Path.GetFullPath(arquivo));

        if (!string.IsNullOrEmpty(pasta)) Directory.CreateDirectory(pasta);
    }

    private static void Carregar(AcademicoDbContext db)
    {
        db.Disciplinas.AddRange(
            Disciplina("CCP0021", "Redes de Computadores", 4, "Computação"),
            Disciplina("MAT0030", "Cálculo A", 4, "Matemática"),
            Disciplina("CCP0031", "Sistemas Distribuídos", 4, "Computação", requisito: "CCP0021"),
            Disciplina("MAT0045", "Cálculo B", 4, "Matemática", requisito: "MAT0030"),
            Disciplina("CCP0040", "Compiladores", 4, "Computação", requisito: "CCP0031"),
            Disciplina("CCP0028", "Banco de Dados II", 4, "Computação"),
            Disciplina("HUM0012", "Ética e Cidadania", 2, "Formação geral"));

        // Todas com Turma.VagasPorTurma vagas; aqui só varia quanto já está ocupado.
        // Horários em horas cheias, de segunda a sexta entre 18:00 e 22:00: é a grade
        // semanal que o portal desenha (quatro faixas de uma hora).
        db.Turmas.AddRange(
            Turma("CCP0031", "A", ocupadas: 8, DayOfWeek.Monday, "18:00", "20:00"),
            // B lotada: pedir CCP0031 B demonstra o SEM_VAGA
            Turma("CCP0031", "B", ocupadas: Dominio.Turma.VagasPorTurma, DayOfWeek.Tuesday, "18:00", "20:00"),
            Turma("MAT0045", "A", ocupadas: 5, DayOfWeek.Monday, "20:00", "22:00"),
            Turma("MAT0045", "B", ocupadas: Dominio.Turma.VagasPorTurma, DayOfWeek.Tuesday, "20:00", "22:00"),
            // Mesmo horário de CCP0031 A
            Turma("CCP0040", "A", ocupadas: 0, DayOfWeek.Monday, "18:00", "20:00"),
            // CCP0021 e MAT0030 não têm pré-requisito e caem no mesmo horário:
            // demonstram o choque de horário
            Turma("CCP0021", "A", ocupadas: 0, DayOfWeek.Wednesday, "19:00", "21:00"),
            Turma("MAT0030", "A", ocupadas: 0, DayOfWeek.Wednesday, "19:00", "21:00"),
            Turma("CCP0028", "A", ocupadas: 3, DayOfWeek.Thursday, "19:00", "22:00"),
            Turma("HUM0012", "A", ocupadas: 0, DayOfWeek.Friday, "18:00", "20:00"));

        db.Alunos.AddRange(
            // Aluno do exemplo do documento: cumpriu os pré-requisitos e está regular
            new Aluno
            {
                Matricula = "2021000123",
                Nome = "Ana Souza",
                Curso = "CCO",
                Historico =
                [
                    new HistoricoAluno { AlunoMatricula = "2021000123", DisciplinaCodigo = "CCP0021" },
                    new HistoricoAluno { AlunoMatricula = "2021000123", DisciplinaCodigo = "MAT0030" }
                ]
            },
            // Pendência financeira: tudo é recusado e sai matricula.rejeitada
            new Aluno
            {
                Matricula = "2021000999",
                Nome = "Bruno Lima",
                Curso = "CCO",
                PendenciaFinanceira = true
            },
            // Calouro sem histórico: recusado por pré-requisito
            new Aluno
            {
                Matricula = "2022000777",
                Nome = "Carla Dias",
                Curso = "SIN"
            });
    }

    private static Disciplina Disciplina(
        string codigo, string nome, int creditos, string area, string? requisito = null) =>
        new()
        {
            Codigo = codigo,
            Nome = nome,
            Creditos = creditos,
            Area = area,
            PreRequisitos = requisito is null
                ? []
                : [new PreRequisito { DisciplinaCodigo = codigo, RequisitoCodigo = requisito }]
        };

    private static Turma Turma(
        string disciplina, string codigo, int ocupadas,
        DayOfWeek dia, string inicio, string fim) =>
        new()
        {
            DisciplinaCodigo = disciplina,
            Codigo = codigo,
            Semestre = Semestre,
            Vagas = Dominio.Turma.VagasPorTurma,
            Ocupadas = ocupadas,
            DiaSemana = dia,
            HoraInicio = TimeOnly.Parse(inicio),
            HoraFim = TimeOnly.Parse(fim)
        };
}
