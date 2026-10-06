using Microsoft.Data.Sqlite;
using Microsoft.EntityFrameworkCore;

namespace UsuarioService.Dados;

/// <summary>
/// Cria o banco SQLite na primeira subida. Não carrega usuários: os de demonstração vêm de
/// <c>dados/usuarios.yml</c>, enviados pelo script de carga para a API.
/// </summary>
public sealed class InicializadorBanco(IServiceProvider provedor, ILogger<InicializadorBanco> logger) : IHostedService
{
    public async Task StartAsync(CancellationToken cancellationToken)
    {
        using var escopo = provedor.CreateScope();
        var db = escopo.ServiceProvider.GetRequiredService<UsuariosDbContext>();

        CriarPastaDoBanco(db.Database.GetConnectionString());

        // Sem migrations: mudou a entidade, apague o volume (docker compose down -v).
        await db.Database.EnsureCreatedAsync(cancellationToken);
        await db.Database.ExecuteSqlRawAsync("PRAGMA journal_mode=WAL;", cancellationToken);

        logger.LogInformation(
            "Banco SQLite pronto: {Usuarios} usuários", await db.Usuarios.CountAsync(cancellationToken));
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
