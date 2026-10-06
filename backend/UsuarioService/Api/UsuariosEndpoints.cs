using System.Net.Mail;
using System.Text.RegularExpressions;
using Microsoft.AspNetCore.Identity;
using Microsoft.Data.Sqlite;
using Microsoft.EntityFrameworkCore;
using UsuarioService.Dados;
using UsuarioService.Dominio;

namespace UsuarioService.Api;

public sealed record CadastroRequest(string? Usuario, string? Senha, string? Email);

public sealed record AutenticacaoRequest(string? Usuario, string? Senha);

/// <summary>O que os outros serviços enxergam do usuário. O hash da senha nunca sai daqui.</summary>
public sealed record UsuarioResposta(
    string Matricula,
    string Usuario,
    string Nome,
    string Email,
    string Curso,
    DateTimeOffset CriadoEm)
{
    public static UsuarioResposta De(Usuario u) => new(u.Matricula, u.Login, u.Nome, u.Email, u.Curso, u.CriadoEm);
}

public sealed record Erro(string Mensagem);

public static partial class UsuariosEndpoints
{
    public const int SenhaMinima = 6;
    public const string CursoPadrao = "CCO";

    [GeneratedRegex("^[a-z0-9][a-z0-9._-]{2,31}$")]
    private static partial Regex LoginValido();

    // Hash de uma senha qualquer: o login inexistente gasta o mesmo tempo que uma senha
    // errada, para a resposta não revelar quais usuários existem.
    private static readonly Lazy<string> HashFicticio =
        new(() => new PasswordHasher<Usuario>().HashPassword(null!, Guid.NewGuid().ToString()));

    public static IEndpointRouteBuilder MapUsuariosEndpoints(this IEndpointRouteBuilder app)
    {
        var api = app.MapGroup("/api").WithTags("Usuários");

        api.MapPost("/usuarios", CadastrarAsync)
            .WithSummary("Cadastra um aluno e gera o número de matrícula");

        api.MapGet("/usuarios/{matricula}", async Task<IResult> (
                    string matricula, UsuariosDbContext db, CancellationToken ct) =>
                await db.Usuarios.AsNoTracking().FirstOrDefaultAsync(u => u.Matricula == matricula, ct) is { } u
                    ? TypedResults.Ok(UsuarioResposta.De(u))
                    : TypedResults.NotFound())
            .WithSummary("Dados de um aluno pela matrícula");

        api.MapPost("/autenticacao", AutenticarAsync)
            .WithSummary("Confere usuário e senha; devolve o aluno ou 401");

        return app;
    }

    private static async Task<IResult> CadastrarAsync(
        CadastroRequest req,
        UsuariosDbContext db,
        IPasswordHasher<Usuario> hasher,
        ILogger<CadastroRequest> logger,
        CancellationToken ct)
    {
        var login = (req.Usuario ?? "").Trim().ToLowerInvariant();
        var email = (req.Email ?? "").Trim();
        var senha = req.Senha ?? "";

        if (!LoginValido().IsMatch(login))
            return TypedResults.BadRequest(new Erro(
                "O usuário deve ter de 3 a 32 caracteres: letras, números, ponto, hífen ou sublinhado."));

        if (!EmailValido(email))
            return TypedResults.BadRequest(new Erro("Informe um e-mail válido."));

        if (senha.Length < SenhaMinima || senha.Length > 128)
            return TypedResults.BadRequest(new Erro($"A senha deve ter de {SenhaMinima} a 128 caracteres."));

        if (await db.Usuarios.AnyAsync(u => u.Login == login, ct))
            return Conflito();

        var usuario = new Usuario
        {
            // Provisória até o Id existir: a matrícula é derivada dele
            Matricula = $"pendente-{Guid.NewGuid():N}",
            Login = login,
            Nome = login,
            Email = email,
            Curso = CursoPadrao,
            CriadoEm = DateTimeOffset.Now
        };
        usuario.SenhaHash = hasher.HashPassword(usuario, senha);

        await using var transacao = await db.Database.BeginTransactionAsync(ct);

        try
        {
            db.Usuarios.Add(usuario);
            await db.SaveChangesAsync(ct);

            usuario.Matricula = $"{usuario.CriadoEm.Year}{usuario.Id:D6}";
            await db.SaveChangesAsync(ct);
            await transacao.CommitAsync(ct);
        }
        catch (DbUpdateException ex) when (ex.InnerException is SqliteException { SqliteErrorCode: 19 })
        {
            // Dois cadastros simultâneos com o mesmo login: o índice único decide.
            return Conflito();
        }

        logger.LogInformation("Usuário {Login} cadastrado com a matrícula {Matricula}", login, usuario.Matricula);

        return TypedResults.Created($"/api/usuarios/{usuario.Matricula}", UsuarioResposta.De(usuario));
    }

    private static async Task<IResult> AutenticarAsync(
        AutenticacaoRequest req,
        UsuariosDbContext db,
        IPasswordHasher<Usuario> hasher,
        CancellationToken ct)
    {
        var login = (req.Usuario ?? "").Trim().ToLowerInvariant();
        var senha = req.Senha ?? "";
        var usuario = await db.Usuarios.FirstOrDefaultAsync(u => u.Login == login, ct);

        if (usuario is null)
        {
            hasher.VerifyHashedPassword(null!, HashFicticio.Value, senha);
            return TypedResults.Unauthorized();
        }

        var resultado = hasher.VerifyHashedPassword(usuario, usuario.SenhaHash, senha);

        if (resultado == PasswordVerificationResult.Failed)
            return TypedResults.Unauthorized();

        if (resultado == PasswordVerificationResult.SuccessRehashNeeded)
        {
            usuario.SenhaHash = hasher.HashPassword(usuario, senha);
            await db.SaveChangesAsync(ct);
        }

        return TypedResults.Ok(UsuarioResposta.De(usuario));
    }

    private static IResult Conflito() =>
        TypedResults.Conflict(new Erro("Este usuário já está em uso. Escolha outro."));

    private static bool EmailValido(string email)
    {
        if (email.Length is 0 or > 254 || email.Contains(' ')) return false;

        return MailAddress.TryCreate(email, out var endereco)
               && endereco.Address == email
               && endereco.Host.Contains('.');
    }
}
