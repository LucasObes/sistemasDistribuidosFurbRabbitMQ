using Microsoft.AspNetCore.Http;
using Microsoft.AspNetCore.Mvc;
using UsuarioService.Models;
using UsuarioService.Servicos;

namespace UsuarioService.Controllers;

/// <summary>Login do Portal: confere usuário e senha.</summary>
[ApiController]
[Route("api/autenticacao")]
[Tags("Usuários")]
public sealed class AutenticacaoController(UsuariosServico usuarios) : ControllerBase
{
    [HttpPost]
    [EndpointSummary("Confere usuário e senha; devolve o aluno ou 401")]
    [ProducesResponseType<UsuarioResposta>(StatusCodes.Status200OK)]
    [ProducesResponseType(StatusCodes.Status401Unauthorized)]
    public async Task<ActionResult<UsuarioResposta>> Autenticar(AutenticacaoRequest req, CancellationToken ct) =>
        await usuarios.AutenticarAsync(req.Usuario, req.Senha, ct) is { } usuario
            ? Ok(UsuarioResposta.De(usuario))
            : Unauthorized();
}
