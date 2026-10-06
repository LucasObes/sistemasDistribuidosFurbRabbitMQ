using MatriculaService.Servicos;
using Microsoft.Data.Sqlite;
using Microsoft.EntityFrameworkCore;

namespace MatriculaService.Dados;

/// <summary>
/// Cria o banco SQLite na primeira subida e reconstrói o cache do catálogo no Redis.
/// Não carrega dados: disciplinas, turmas e a situação acadêmica dos alunos vêm de
/// <c>dados/academico.yml</c>, enviados pelo script de carga para a API.
/// </summary>
public sealed class InicializadorBanco(
    IServiceProvider provedor,
    CatalogoAcademico catalogo,
    ILogger<InicializadorBanco> logger) : IHostedService
{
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

        logger.LogInformation(
            "Banco SQLite pronto: {Disciplinas} disciplinas, {Turmas} turmas, {Alunos} alunos e {Matriculas} matrículas",
            await db.Disciplinas.CountAsync(cancellationToken),
            await db.Turmas.CountAsync(cancellationToken),
            await db.Alunos.CountAsync(cancellationToken),
            await db.Matriculas.CountAsync(cancellationToken));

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
}
