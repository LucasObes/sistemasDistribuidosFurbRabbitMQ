namespace MatriculaService.Models;

/// <summary>Aluno como o Serviço de Usuários devolve em <c>GET /api/usuarios/{matricula}</c>.</summary>
public sealed record UsuarioCadastrado(string Matricula, string Usuario, string Nome, string Email, string Curso);
