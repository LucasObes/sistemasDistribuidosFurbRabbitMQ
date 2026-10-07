namespace UsuarioService.Dominio;

/// <summary>
/// Identidade do aluno: login, senha e contato. Os dados acadêmicos (histórico,
/// pendência financeira, matrículas) ficam no Serviço Acadêmico, ligados pela matrícula.
/// </summary>
public sealed class Usuario
{
    public int Id { get; set; }

    /// <summary>Número de matrícula do aluno, gerado no cadastro: ano + sequência (2026000004).</summary>
    public required string Matricula { get; set; }

    /// <summary>Login, sempre em minúsculas.</summary>
    public required string Login { get; set; }

    public required string Nome { get; set; }
    public required string Email { get; set; }
    public required string Curso { get; set; }

    /// <summary>Hash PBKDF2 do <c>PasswordHasher</c> do ASP.NET Core Identity; a senha nunca é gravada.</summary>
    public string SenhaHash { get; set; } = "";

    public DateTimeOffset CriadoEm { get; set; }
}
