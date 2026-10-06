using Microsoft.AspNetCore.Identity;
using Microsoft.Data.Sqlite;
using Microsoft.EntityFrameworkCore;
using UsuarioService.Dominio;

namespace UsuarioService.Dados;

/// <summary>
/// Cria o banco na primeira subida e cadastra os alunos de demonstração, os mesmos que
/// o Serviço Acadêmico já conhece. O login deles é o próprio número de matrícula e a
/// senha vem de <c>DEMO_PASSWORD</c> (o <c>APP_DEMO_PASSWORD</c> do .env).
/// </summary>
public sealed class DadosIniciais(
    IServiceProvider provedor,
    IPasswordHasher<Usuario> hasher,
    IConfiguration configuracao,
    ILogger<DadosIniciais> logger) : IHostedService
{
    public async Task StartAsync(CancellationToken cancellationToken)
    {
        using var escopo = provedor.CreateScope();
        var db = escopo.ServiceProvider.GetRequiredService<UsuariosDbContext>();

        CriarPastaDoBanco(db.Database.GetConnectionString());

        // Sem migrations: mudou a entidade, apague o volume (docker compose down -v).
        await db.Database.EnsureCreatedAsync(cancellationToken);
        await db.Database.ExecuteSqlRawAsync("PRAGMA journal_mode=WAL;", cancellationToken);

        if (await db.Usuarios.AnyAsync(cancellationToken))
        {
            logger.LogInformation(
                "Banco SQLite existente: {Usuarios} usuários", await db.Usuarios.CountAsync(cancellationToken));
            return;
        }

        var senha = configuracao["DEMO_PASSWORD"] is { Length: > 0 } s ? s : "matricula123";
        var email = configuracao["DEMO_EMAIL"] is { Length: > 0 } e ? e : "aluno@example.com";

        Usuario Demo(string matricula, string nome, string curso)
        {
            var usuario = new Usuario
            {
                Matricula = matricula,
                Login = matricula,
                Nome = nome,
                Email = email,
                Curso = curso,
                CriadoEm = DateTimeOffset.Now
            };
            usuario.SenhaHash = hasher.HashPassword(usuario, senha);
            return usuario;
        }

        db.Usuarios.AddRange(
            Demo("2021000123", "Ana Souza", "CCO"),
            // Pendência financeira no Serviço Acadêmico: tudo é recusado
            Demo("2021000999", "Bruno Lima", "CCO"),
            // Calouro sem histórico: recusado por pré-requisito
            Demo("2022000777", "Carla Dias", "SIN"));

        await db.SaveChangesAsync(cancellationToken);

        logger.LogInformation("Banco SQLite criado com {Usuarios} usuários de demonstração", 3);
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
