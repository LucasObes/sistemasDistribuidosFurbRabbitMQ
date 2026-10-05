using MatriculaService.Dominio;
using Microsoft.EntityFrameworkCore;

namespace MatriculaService.Dados;

/// <summary>
/// Carga inicial do banco in-memory. Como o banco vive só enquanto o serviço roda,
/// os dados são recriados a cada inicialização.
///
/// O catálogo de disciplinas aqui é complementar, não obrigatório: ele existe só para
/// guardar o que a mensagem do Portal não traz (pré-requisito e horário da turma).
/// Disciplina ou turma que não estiver nesta lista é criada quando a solicitação chega.
/// </summary>
public sealed class DadosIniciais(IServiceProvider provedor, ILogger<DadosIniciais> logger) : IHostedService
{
    public const string Semestre = "2026/2";

    public async Task StartAsync(CancellationToken cancellationToken)
    {
        using var escopo = provedor.CreateScope();
        var db = escopo.ServiceProvider.GetRequiredService<AcademicoDbContext>();

        if (await db.Alunos.AnyAsync(cancellationToken)) return;

        db.Disciplinas.AddRange(
            new Disciplina { Codigo = "CCP0021", Nome = "Redes de Computadores" },
            new Disciplina { Codigo = "MAT0030", Nome = "Cálculo A" },
            new Disciplina
            {
                Codigo = "CCP0031",
                Nome = "Sistemas Distribuídos",
                PreRequisitos = [new PreRequisito { DisciplinaCodigo = "CCP0031", RequisitoCodigo = "CCP0021" }]
            },
            new Disciplina
            {
                Codigo = "MAT0045",
                Nome = "Cálculo B",
                PreRequisitos = [new PreRequisito { DisciplinaCodigo = "MAT0045", RequisitoCodigo = "MAT0030" }]
            },
            new Disciplina
            {
                Codigo = "CCP0040",
                Nome = "Compiladores",
                PreRequisitos = [new PreRequisito { DisciplinaCodigo = "CCP0040", RequisitoCodigo = "CCP0031" }]
            });

        // Toda turma tem Turma.VagasPorTurma vagas; aqui só varia quanto já está ocupado.
        db.Turmas.AddRange(
            Turma("CCP0031", "A", ocupadas: 8, DayOfWeek.Monday, "19:00", "20:40"),
            // B lotada: pedir CCP0031 B demonstra o SEM_VAGA
            Turma("CCP0031", "B", ocupadas: Dominio.Turma.VagasPorTurma, DayOfWeek.Tuesday, "19:00", "20:40"),
            Turma("MAT0045", "A", ocupadas: 5, DayOfWeek.Monday, "20:50", "22:30"),
            Turma("MAT0045", "B", ocupadas: Dominio.Turma.VagasPorTurma, DayOfWeek.Tuesday, "20:50", "22:30"),
            Turma("CCP0040", "A", ocupadas: 0, DayOfWeek.Monday, "19:00", "20:40"),
            // CCP0021 e MAT0030 não têm pré-requisito e caem no mesmo horário:
            // pedir as duas na mesma solicitação demonstra o choque de horário
            Turma("CCP0021", "A", ocupadas: 0, DayOfWeek.Wednesday, "19:00", "20:40"),
            Turma("MAT0030", "A", ocupadas: 0, DayOfWeek.Wednesday, "19:00", "20:40"));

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

        await db.SaveChangesAsync(cancellationToken);

        logger.LogInformation(
            "Banco in-memory carregado: {Alunos} alunos, {Disciplinas} disciplinas e {Turmas} turmas de catálogo do semestre {Semestre}, {Vagas} vagas por turma",
            await db.Alunos.CountAsync(cancellationToken),
            await db.Disciplinas.CountAsync(cancellationToken),
            await db.Turmas.CountAsync(cancellationToken),
            Semestre,
            Dominio.Turma.VagasPorTurma);
    }

    public Task StopAsync(CancellationToken cancellationToken) => Task.CompletedTask;

    private static Turma Turma(
        string disciplina, string codigo, int ocupadas,
        DayOfWeek dia, string inicio, string fim) =>
        new()
        {
            DisciplinaCodigo = disciplina,
            Codigo = codigo,
            Semestre = Semestre,
            Ocupadas = ocupadas,
            DiaSemana = dia,
            HoraInicio = TimeOnly.Parse(inicio),
            HoraFim = TimeOnly.Parse(fim)
        };
}