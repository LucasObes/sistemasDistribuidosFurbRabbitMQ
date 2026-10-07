using System.Net.Mail;
using System.Text.RegularExpressions;
using Microsoft.AspNetCore.Identity;
using Microsoft.Data.Sqlite;
using Microsoft.EntityFrameworkCore;
using UsuarioService.Dados;
using UsuarioService.Dominio;
using UsuarioService.Models;

namespace UsuarioService.Servicos;

public enum StatusCadastro
{
    Criado,
    Atualizado,
    Invalido,
    UsuarioEmUso
}

/// <summary>Resultado do cadastro. Em caso de recusa, <see cref="Mensagem"/> vai direto para o aluno.</summary>
public sealed record ResultadoCadastro(StatusCadastro Status, Usuario? Usuario = null, string? Mensagem = null)
{
    public static ResultadoCadastro Criado(Usuario usuario) => new(StatusCadastro.Criado, usuario);

    public static ResultadoCadastro Atualizado(Usuario usuario) => new(StatusCadastro.Atualizado, usuario);

    public static ResultadoCadastro Invalido(string mensagem) => new(StatusCadastro.Invalido, Mensagem: mensagem);

    public static ResultadoCadastro EmUso() =>
        new(StatusCadastro.UsuarioEmUso, Mensagem: "Este usuário já está em uso. Escolha outro.");
}

/// <summary>Regras de cadastro, autenticação e consulta de alunos.</summary>
public sealed partial class UsuariosServico(
    UsuariosDbContext db,
    IPasswordHasher<Usuario> hasher,
    ILogger<UsuariosServico> logger)
{
    public const int SenhaMinima = 6;
    public const int SenhaMaxima = 128;
    public const string CursoPadrao = "CCO";

    [GeneratedRegex("^[a-z0-9][a-z0-9._-]{2,31}$")]
    private static partial Regex LoginValido();

    [GeneratedRegex(@"^\d{4,20}$")]
    private static partial Regex MatriculaValida();

    // Hash de uma senha qualquer: o login inexistente gasta o mesmo tempo que uma senha
    // errada, para a resposta não revelar quais usuários existem.
    private static readonly Lazy<string> HashFicticio =
        new(() => new PasswordHasher<Usuario>().HashPassword(null!, Guid.NewGuid().ToString()));

    public async Task<ResultadoCadastro> CadastrarAsync(CadastroRequest req, CancellationToken ct)
    {
        var login = Normalizar(req.Usuario);
        var email = (req.Email ?? "").Trim();
        var senha = req.Senha ?? "";

        if (Validar(login, email, senha) is { } erro)
            return ResultadoCadastro.Invalido(erro);

        if (await db.Usuarios.AnyAsync(u => u.Login == login, ct))
            return ResultadoCadastro.EmUso();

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
            return ResultadoCadastro.EmUso();
        }

        logger.LogInformation("Usuário {Login} cadastrado com a matrícula {Matricula}", login, usuario.Matricula);

        return ResultadoCadastro.Criado(usuario);
    }

    /// <summary>
    /// Cria ou atualiza o usuário com a matrícula informada. Usado pela carga de
    /// <c>dados/usuarios.yml</c>: repetir o mesmo pedido não duplica nada, só reaplica os dados
    /// (inclusive a senha). As regras de usuário, e-mail e senha são as mesmas do cadastro.
    /// </summary>
    public async Task<ResultadoCadastro> SalvarAsync(string matricula, UsuarioCargaRequest req, CancellationToken ct)
    {
        matricula = matricula.Trim();
        var login = Normalizar(req.Usuario);
        var email = (req.Email ?? "").Trim();
        var senha = req.Senha ?? "";
        var nome = string.IsNullOrWhiteSpace(req.Nome) ? login : req.Nome.Trim();
        var curso = string.IsNullOrWhiteSpace(req.Curso) ? CursoPadrao : req.Curso.Trim().ToUpperInvariant();

        if (!MatriculaValida().IsMatch(matricula))
            return ResultadoCadastro.Invalido($"Matrícula inválida: {matricula}. Use de 4 a 20 números.");

        if (Validar(login, email, senha) is { } erro)
            return ResultadoCadastro.Invalido($"Usuário {matricula}: {erro}");

        if (nome.Length > 120 || curso.Length > 10)
            return ResultadoCadastro.Invalido($"Usuário {matricula}: nome até 120 e curso até 10 caracteres.");

        if (await db.Usuarios.AnyAsync(u => u.Login == login && u.Matricula != matricula, ct))
            return ResultadoCadastro.EmUso();

        var usuario = await db.Usuarios.FirstOrDefaultAsync(u => u.Matricula == matricula, ct);
        var criado = usuario is null;

        if (usuario is null)
        {
            usuario = new Usuario
            {
                Matricula = matricula,
                Login = login,
                Nome = nome,
                Email = email,
                Curso = curso,
                CriadoEm = DateTimeOffset.Now
            };
            db.Usuarios.Add(usuario);
        }

        usuario.Login = login;
        usuario.Nome = nome;
        usuario.Email = email;
        usuario.Curso = curso;

        // Senha igual à gravada: mantém o hash, para a carga repetida não regravar à toa.
        if (criado || hasher.VerifyHashedPassword(usuario, usuario.SenhaHash, senha) == PasswordVerificationResult.Failed)
            usuario.SenhaHash = hasher.HashPassword(usuario, senha);

        try
        {
            await db.SaveChangesAsync(ct);
        }
        catch (DbUpdateException ex) when (ex.InnerException is SqliteException { SqliteErrorCode: 19 })
        {
            return ResultadoCadastro.EmUso();
        }

        logger.LogInformation(
            "Usuário {Login} ({Matricula}) {Acao} pela carga", login, matricula, criado ? "criado" : "atualizado");

        return criado ? ResultadoCadastro.Criado(usuario) : ResultadoCadastro.Atualizado(usuario);
    }

    /// <returns>O usuário, ou null para usuário inexistente ou senha incorreta.</returns>
    public async Task<Usuario?> AutenticarAsync(string? usuario, string? senha, CancellationToken ct)
    {
        var login = Normalizar(usuario);
        senha ??= "";
        var encontrado = await db.Usuarios.FirstOrDefaultAsync(u => u.Login == login, ct);

        if (encontrado is null)
        {
            hasher.VerifyHashedPassword(null!, HashFicticio.Value, senha);
            return null;
        }

        var resultado = hasher.VerifyHashedPassword(encontrado, encontrado.SenhaHash, senha);

        if (resultado == PasswordVerificationResult.Failed)
            return null;

        if (resultado == PasswordVerificationResult.SuccessRehashNeeded)
        {
            encontrado.SenhaHash = hasher.HashPassword(encontrado, senha);
            await db.SaveChangesAsync(ct);
        }

        return encontrado;
    }

    public Task<Usuario?> BuscarAsync(string matricula, CancellationToken ct) =>
        db.Usuarios.AsNoTracking().FirstOrDefaultAsync(u => u.Matricula == matricula, ct);

    private static string Normalizar(string? login) => (login ?? "").Trim().ToLowerInvariant();

    /// <returns>A mensagem para o aluno, ou null se usuário, e-mail e senha forem válidos.</returns>
    private static string? Validar(string login, string email, string senha)
    {
        if (!LoginValido().IsMatch(login))
            return "O usuário deve ter de 3 a 32 caracteres: letras, números, ponto, hífen ou sublinhado.";

        if (!EmailValido(email))
            return "Informe um e-mail válido.";

        if (senha.Length < SenhaMinima || senha.Length > SenhaMaxima)
            return $"A senha deve ter de {SenhaMinima} a {SenhaMaxima} caracteres.";

        return null;
    }

    private static bool EmailValido(string email)
    {
        if (email.Length is 0 or > 254 || email.Contains(' ')) return false;

        return MailAddress.TryCreate(email, out var endereco)
               && endereco.Address == email
               && endereco.Host.Contains('.');
    }
}
