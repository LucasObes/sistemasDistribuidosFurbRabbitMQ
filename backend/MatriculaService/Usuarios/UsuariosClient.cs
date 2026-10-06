using System.Net;
using System.Net.Http.Json;

namespace MatriculaService.Usuarios;

public sealed record UsuarioCadastrado(string Matricula, string Usuario, string Nome, string Email, string Curso);

/// <summary>
/// Consulta ao Serviço de Usuários, dono da identidade do aluno. Usada quando chega uma
/// solicitação de um aluno que ainda não tem registro acadêmico neste serviço.
/// </summary>
public sealed class UsuariosClient(HttpClient http)
{
    /// <returns>O aluno, ou null se a matrícula não existir.</returns>
    /// <exception cref="HttpRequestException">Serviço fora do ar ou com erro: falha transitória.</exception>
    public async Task<UsuarioCadastrado?> BuscarAsync(string matricula, CancellationToken ct)
    {
        using var resposta = await http.GetAsync($"api/usuarios/{Uri.EscapeDataString(matricula)}", ct);

        if (resposta.StatusCode == HttpStatusCode.NotFound) return null;

        resposta.EnsureSuccessStatusCode();

        return await resposta.Content.ReadFromJsonAsync<UsuarioCadastrado>(ct)
               ?? throw new HttpRequestException("Resposta vazia do Serviço de Usuários");
    }
}
