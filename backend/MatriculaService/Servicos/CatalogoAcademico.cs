using System.Globalization;
using System.Text.Json;
using System.Text.Json.Serialization;
using MatriculaService.Configuracao;
using MatriculaService.Dados;
using MatriculaService.Dominio;
using MatriculaService.Models;
using Microsoft.EntityFrameworkCore;
using Microsoft.Extensions.Options;
using StackExchange.Redis;

namespace MatriculaService.Servicos;

/// <summary>
/// Catálogo acadêmico servido ao Portal pela API. O SQLite é a fonte da verdade; o Redis
/// guarda uma cópia de leitura para aguentar a abertura da matrícula, quando todos os
/// alunos abrem a tela ao mesmo tempo:
/// <list type="bullet">
///   <item><c>academico:disciplinas</c> — JSON com todas as disciplinas</item>
///   <item><c>academico:turmas:{semestre}</c> — JSON com as turmas (dados estáticos)</item>
///   <item><c>academico:vagas:{semestre}</c> — hash <c>CCP0031:A</c> → vagas ocupadas</item>
/// </list>
/// As vagas ficam num hash à parte para que cada matrícula atualize só um campo, sem
/// reescrever o catálogo. Com o Redis fora do ar, tudo é lido do SQLite.
/// </summary>
public sealed class CatalogoAcademico(
    IServiceScopeFactory escopos,
    IConnectionMultiplexer redis,
    IOptions<RedisOptions> options,
    ILogger<CatalogoAcademico> logger)
{
    private const string Prefixo = "academico:";
    private const string ChaveDisciplinas = Prefixo + "disciplinas";

    private static readonly JsonSerializerOptions Json = new(JsonSerializerDefaults.Web)
    {
        Converters = { new JsonStringEnumConverter() }
    };

    private TimeSpan Ttl => TimeSpan.FromSeconds(options.Value.TtlSegundos);

    // 1 enquanto o Redis estiver fora ou depois de uma escrita perdida.
    private int _indisponivel;

    private static string ChaveTurmas(string semestre) => $"{Prefixo}turmas:{semestre}";

    private static string ChaveVagas(string semestre) => $"{Prefixo}vagas:{semestre}";

    public async Task<IReadOnlyList<DisciplinaCatalogo>> DisciplinasAsync(CancellationToken ct)
    {
        try
        {
            if (await CacheAsync(ct) is { } cache)
            {
                var json = await cache.StringGetAsync(ChaveDisciplinas);

                if (json.HasValue)
                    return JsonSerializer.Deserialize<List<DisciplinaCatalogo>>(json.ToString(), Json)!;
            }
        }
        catch (Exception ex) when (FalhaDeCache(ex))
        {
            AvisarFalha(ex);
        }

        var disciplinas = await CarregarDisciplinasAsync(ct);
        await GravarDisciplinasAsync(disciplinas, ct);

        return disciplinas;
    }

    public async Task<IReadOnlyList<TurmaCatalogo>> TurmasAsync(string semestre, CancellationToken ct)
    {
        try
        {
            if (await CacheAsync(ct) is { } cache)
            {
                var turmasTask = cache.StringGetAsync(ChaveTurmas(semestre));
                var vagasTask = cache.HashGetAllAsync(ChaveVagas(semestre));
                var json = await turmasTask;
                var vagas = await vagasTask;

                if (json.HasValue)
                {
                    var turmas = JsonSerializer.Deserialize<List<TurmaCatalogo>>(json.ToString(), Json)!;
                    var ocupadas = vagas.ToDictionary(e => e.Name.ToString(), e => (int)e.Value);

                    // Hash incompleto (expirou e foi recriado só com a turma atualizada): recarrega.
                    if (turmas.All(t => ocupadas.ContainsKey(t.Chave)))
                        return turmas.Select(t => t with { Ocupadas = ocupadas[t.Chave] }).ToList();
                }
            }
        }
        catch (Exception ex) when (FalhaDeCache(ex))
        {
            AvisarFalha(ex);
        }

        var doBanco = await CarregarTurmasAsync(semestre, ct);
        await GravarTurmasAsync(semestre, doBanco, ct);

        return doBanco;
    }

    public async Task<DisciplinaComTurmas?> DisciplinaAsync(string codigo, string semestre, CancellationToken ct)
    {
        var disciplina = (await DisciplinasAsync(ct))
            .FirstOrDefault(d => string.Equals(d.Codigo, codigo, StringComparison.OrdinalIgnoreCase));

        if (disciplina is null) return null;

        var turmas = (await TurmasAsync(semestre, ct))
            .Where(t => t.Disciplina == disciplina.Codigo)
            .ToList();

        return new DisciplinaComTurmas(
            disciplina.Codigo, disciplina.Nome, disciplina.Creditos, disciplina.Area,
            disciplina.PreRequisitos, turmas);
    }

    public async Task<TurmaCatalogo?> TurmaAsync(string disciplina, string turma, string semestre, CancellationToken ct) =>
        (await TurmasAsync(semestre, ct)).FirstOrDefault(t =>
            string.Equals(t.Disciplina, disciplina, StringComparison.OrdinalIgnoreCase)
            && string.Equals(t.Turma, turma, StringComparison.OrdinalIgnoreCase));

    /// <summary>
    /// Chamado depois que a matrícula foi gravada no SQLite. Se o Redis estiver fora,
    /// a atualização é perdida, mas o cache inteiro é reconstruído quando ele voltar;
    /// a regra de vaga sempre usa o SQLite.
    /// </summary>
    public async Task AtualizarVagasAsync(string semestre, IReadOnlyCollection<Turma> turmas, CancellationToken ct)
    {
        if (turmas.Count == 0) return;

        try
        {
            if (await CacheAsync(ct) is not { } cache) return;

            var campos = turmas
                .Select(t => new HashEntry(TurmaCatalogo.ChaveDe(t.DisciplinaCodigo, t.Codigo), t.Ocupadas))
                .ToArray();

            await cache.HashSetAsync(ChaveVagas(semestre), campos);
        }
        catch (Exception ex) when (FalhaDeCache(ex))
        {
            AvisarFalha(ex);
        }
    }

    /// <summary>
    /// Apaga a cópia do catálogo no Redis depois de uma alteração em disciplina ou turma.
    /// A próxima leitura recarrega do SQLite, como num cache vazio.
    /// </summary>
    public async Task InvalidarAsync(CancellationToken ct)
    {
        try
        {
            if (await CacheAsync(ct) is not { } cache) return;

            List<string> semestres;

            using (var escopo = escopos.CreateScope())
            {
                var db = escopo.ServiceProvider.GetRequiredService<AcademicoDbContext>();
                semestres = await db.Turmas.Select(t => t.Semestre).Distinct().ToListAsync(ct);
            }

            var chaves = semestres
                .SelectMany(s => new RedisKey[] { ChaveTurmas(s), ChaveVagas(s) })
                .Append(ChaveDisciplinas)
                .ToArray();

            await cache.KeyDeleteAsync(chaves);
        }
        catch (Exception ex) when (FalhaDeCache(ex))
        {
            AvisarFalha(ex);
        }
    }

    /// <summary>
    /// Reconstrói o cache a partir do SQLite. Roda na subida, porque o volume do Redis
    /// pode ter sobrevivido a um banco recriado, e quando o Redis volta depois de uma queda.
    /// </summary>
    public async Task RecarregarAsync(CancellationToken ct)
    {
        var disciplinas = await CarregarDisciplinasAsync(ct);
        await GravarDisciplinasAsync(disciplinas, ct);

        List<string> semestres;

        using (var escopo = escopos.CreateScope())
        {
            var db = escopo.ServiceProvider.GetRequiredService<AcademicoDbContext>();
            semestres = await db.Turmas.Select(t => t.Semestre).Distinct().ToListAsync(ct);
        }

        foreach (var semestre in semestres)
            await GravarTurmasAsync(semestre, await CarregarTurmasAsync(semestre, ct), ct);

        if (redis.IsConnected)
        {
            logger.LogInformation(
                "Catálogo carregado no Redis: {Disciplinas} disciplinas, semestres {Semestres}",
                disciplinas.Count, string.Join(", ", semestres));
        }
    }

    private async Task GravarDisciplinasAsync(IReadOnlyList<DisciplinaCatalogo> disciplinas, CancellationToken ct)
    {
        try
        {
            if (await CacheAsync(ct) is not { } cache) return;

            await cache.StringSetAsync(ChaveDisciplinas, JsonSerializer.Serialize(disciplinas, Json), Ttl);
        }
        catch (Exception ex) when (FalhaDeCache(ex))
        {
            AvisarFalha(ex);
        }
    }

    private async Task GravarTurmasAsync(string semestre, IReadOnlyList<TurmaCatalogo> turmas, CancellationToken ct)
    {
        try
        {
            if (await CacheAsync(ct) is not { } cache) return;

            var chaveVagas = ChaveVagas(semestre);
            var transacao = cache.CreateTransaction();

            _ = transacao.StringSetAsync(ChaveTurmas(semestre), JsonSerializer.Serialize(turmas, Json), Ttl);
            _ = transacao.KeyDeleteAsync(chaveVagas);

            if (turmas.Count > 0)
            {
                _ = transacao.HashSetAsync(chaveVagas, turmas.Select(t => new HashEntry(t.Chave, t.Ocupadas)).ToArray());
                _ = transacao.KeyExpireAsync(chaveVagas, Ttl);
            }

            await transacao.ExecuteAsync();
        }
        catch (Exception ex) when (FalhaDeCache(ex))
        {
            AvisarFalha(ex);
        }
    }

    /// <summary>
    /// Devolve null enquanto o Redis estiver desconectado, para não esperar o timeout a
    /// cada requisição. Na volta, reconstrói o cache: as vagas mudaram sem ele.
    /// </summary>
    private async Task<IDatabase?> CacheAsync(CancellationToken ct)
    {
        if (!redis.IsConnected)
        {
            if (Interlocked.Exchange(ref _indisponivel, 1) == 0)
                logger.LogWarning("Redis desconectado; o catálogo será lido do SQLite até ele voltar");

            return null;
        }

        if (Interlocked.Exchange(ref _indisponivel, 0) == 1)
        {
            logger.LogInformation("Redis de volta; reconstruindo o cache do catálogo");
            await RecarregarAsync(ct);
        }

        return redis.GetDatabase();
    }

    private async Task<List<DisciplinaCatalogo>> CarregarDisciplinasAsync(CancellationToken ct)
    {
        using var escopo = escopos.CreateScope();
        var db = escopo.ServiceProvider.GetRequiredService<AcademicoDbContext>();

        var disciplinas = await db.Disciplinas
            .AsNoTracking()
            .Include(d => d.PreRequisitos)
            .OrderBy(d => d.Codigo)
            .ToListAsync(ct);

        return disciplinas
            .Select(d => new DisciplinaCatalogo(d.Codigo, d.Nome, d.Creditos, d.Area, PreRequisitosDe(d)))
            .ToList();
    }

    private async Task<List<TurmaCatalogo>> CarregarTurmasAsync(string semestre, CancellationToken ct)
    {
        using var escopo = escopos.CreateScope();
        var db = escopo.ServiceProvider.GetRequiredService<AcademicoDbContext>();

        var turmas = await db.Turmas
            .AsNoTracking()
            .Include(t => t.Disciplina!)
            .ThenInclude(d => d.PreRequisitos)
            .Where(t => t.Semestre == semestre)
            .OrderBy(t => t.DisciplinaCodigo)
            .ThenBy(t => t.Codigo)
            .ToListAsync(ct);

        return turmas
            .Select(t => new TurmaCatalogo(
                t.DisciplinaCodigo,
                t.Disciplina!.Nome,
                t.Codigo,
                t.Semestre,
                t.Disciplina.Creditos,
                t.Disciplina.Area,
                PreRequisitosDe(t.Disciplina),
                t.DiaSemana,
                t.HoraInicio?.ToString("HH:mm", CultureInfo.InvariantCulture),
                t.HoraFim?.ToString("HH:mm", CultureInfo.InvariantCulture),
                t.Vagas,
                t.Ocupadas))
            .ToList();
    }

    private static List<string> PreRequisitosDe(Disciplina d) =>
        d.PreRequisitos.Select(p => p.RequisitoCodigo).Order().ToList();

    // RedisTimeoutException herda de TimeoutException, não de RedisException.
    private static bool FalhaDeCache(Exception ex) =>
        ex is RedisException or TimeoutException or JsonException;

    private void AvisarFalha(Exception ex)
    {
        // Uma escrita perdida deixa o cache defasado: força a reconstrução no próximo acesso.
        Interlocked.Exchange(ref _indisponivel, 1);
        logger.LogWarning("Redis indisponível ({Erro}); usando o SQLite", ex.Message);
    }
}
