using UsuarioService.Dominio;

namespace UsuarioService.Models;

// Contratos da API de usuários. Os campos de entrada são anuláveis: a validação é do
// UsuariosServico, que devolve uma mensagem pronta para o aluno em vez do erro padrão.

/// <summary>Corpo de <c>POST /api/usuarios</c>.</summary>
public sealed record CadastroRequest(string? Usuario, string? Senha, string? Email);

/// <summary>Corpo de <c>POST /api/autenticacao</c>.</summary>
public sealed record AutenticacaoRequest(string? Usuario, string? Senha);

/// <summary>
/// Corpo de <c>PUT /api/usuarios/{matricula}</c>, usado pela carga de dados/usuarios.yml.
/// Diferente do cadastro do Portal, a matrícula vem de fora e nome e curso podem ser informados.
/// </summary>
public sealed record UsuarioCargaRequest(string? Usuario, string? Senha, string? Email, string? Nome, string? Curso);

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

/// <summary>Erro de cadastro com a mensagem para exibir ao aluno.</summary>
public sealed record Erro(string Mensagem);
