namespace MatriculaService.Dominio;

public sealed class Aluno
{
    public required string Matricula { get; set; }
    public required string Nome { get; set; }
    public required string Curso { get; set; }
    public bool PendenciaFinanceira { get; set; }

    public List<HistoricoAluno> Historico { get; set; } = [];
}

/// <summary>Disciplina já concluída pelo aluno, usada na regra de pré-requisito.</summary>
public sealed class HistoricoAluno
{
    public int Id { get; set; }
    public required string AlunoMatricula { get; set; }
    public required string DisciplinaCodigo { get; set; }

    public Aluno? Aluno { get; set; }
}

public sealed class Disciplina
{
    public required string Codigo { get; set; }
    public required string Nome { get; set; }

    /// <summary>
    /// Criada a partir de uma mensagem do Portal, e não do catálogo da instituição.
    /// Não tem pré-requisito cadastrado nem nome oficial.
    /// </summary>
    public bool CriadaPelaSolicitacao { get; set; }

    public List<PreRequisito> PreRequisitos { get; set; } = [];
    public List<Turma> Turmas { get; set; } = [];
}

public sealed class PreRequisito
{
    public int Id { get; set; }
    public required string DisciplinaCodigo { get; set; }

    /// <summary>Disciplina que precisa estar concluída antes.</summary>
    public required string RequisitoCodigo { get; set; }

    public Disciplina? Disciplina { get; set; }
}

public sealed class Turma
{
    public int Id { get; set; }
    public required string DisciplinaCodigo { get; set; }

    /// <summary>Letra da turma dentro da disciplina: A, B, ...</summary>
    public required string Codigo { get; set; }
    public required string Semestre { get; set; }

    /// <summary>
    /// Limite fixo de vagas de qualquer turma. Deixa o cenário de turma lotada
    /// fácil de demonstrar: dez matrículas na mesma turma e a próxima sai com SEM_VAGA.
    /// </summary>
    public const int VagasPorTurma = 10;

    public int Ocupadas { get; set; }

    // Nulos nas turmas criadas a partir da solicitação: o Portal manda apenas
    // código e turma, sem horário.
    public DayOfWeek? DiaSemana { get; set; }
    public TimeOnly? HoraInicio { get; set; }
    public TimeOnly? HoraFim { get; set; }

    public bool CriadaPelaSolicitacao { get; set; }

    public Disciplina? Disciplina { get; set; }

    public bool TemVaga => Ocupadas < VagasPorTurma;

    public bool TemHorario => DiaSemana is not null && HoraInicio is not null && HoraFim is not null;

    /// <summary>
    /// Sem horário cadastrado não dá para afirmar que há choque, então as duas passam.
    /// </summary>
    public bool ChocaCom(Turma outra)
    {
        if (!TemHorario || !outra.TemHorario) return false;

        return DiaSemana == outra.DiaSemana
               && HoraInicio < outra.HoraFim
               && outra.HoraInicio < HoraFim;
    }
}

public sealed class MatriculaRealizada
{
    public int Id { get; set; }
    public required string Protocolo { get; set; }
    public required string AlunoMatricula { get; set; }
    public required string Semestre { get; set; }
    public int TurmaId { get; set; }
    public DateTimeOffset EfetivadaEm { get; set; }

    public Turma? Turma { get; set; }
}

/// <summary>
/// Tabela de controle da idempotência (seção 2.5). O protocolo é gravado junto com a
/// matrícula; se a mesma mensagem for entregue de novo, o resultado guardado é
/// republicado sem reprocessar as regras nem ocupar vaga duas vezes.
/// </summary>
public sealed class ProtocoloProcessado
{
    public required string Protocolo { get; set; }
    public required string ResultadoJson { get; set; }
    public required string RoutingKey { get; set; }
    public DateTimeOffset ProcessadoEm { get; set; }
}