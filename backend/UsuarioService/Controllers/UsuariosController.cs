using Microsoft.AspNetCore.Http;
using Microsoft.AspNetCore.Mvc;
using UsuarioService.Configuracao;
using UsuarioService.Models;
using UsuarioService.Servicos;

namespace UsuarioService.Controllers;

/// <summary>Cadastro e consulta de alunos. Usado pelo Portal e pelo Serviço Acadêmico.</summary>
[ApiController]
[Route("api/usuarios")]
[Tags("Usuários")]
public sealed class UsuariosController(UsuariosServico usuarios) : ControllerBase
{
    [HttpPost]
    [EndpointSummary("Cadastra um aluno e gera o número de matrícula")]
    [ProducesResponseType<UsuarioResposta>(StatusCodes.Status201Created)]
    [ProducesResponseType<Erro>(StatusCodes.Status400BadRequest)]
    [ProducesResponseType<Erro>(StatusCodes.Status409Conflict)]
    public async Task<IActionResult> Cadastrar(CadastroRequest req, CancellationToken ct)
    {
        var resultado = await usuarios.CadastrarAsync(req, ct);

        return resultado.Status switch
        {
            StatusCadastro.Criado => CreatedAtAction(
                nameof(Buscar),
                new { matricula = resultado.Usuario!.Matricula },
                UsuarioResposta.De(resultado.Usuario)),
            StatusCadastro.UsuarioEmUso => Conflict(new Erro(resultado.Mensagem!)),
            _ => BadRequest(new Erro(resultado.Mensagem!))
        };
    }

    [HttpGet("{matricula}")]
    [EndpointSummary("Dados de um aluno pela matrícula")]
    [ProducesResponseType<UsuarioResposta>(StatusCodes.Status200OK)]
    [ProducesResponseType(StatusCodes.Status404NotFound)]
    public async Task<ActionResult<UsuarioResposta>> Buscar(string matricula, CancellationToken ct) =>
        await usuarios.BuscarAsync(matricula, ct) is { } usuario
            ? Ok(UsuarioResposta.De(usuario))
            : NotFound();

    [HttpPut("{matricula}")]
    [TokenAdmin]
    [EndpointSummary("Cria ou atualiza um aluno com a matrícula informada (carga de dados; exige X-Admin-Token)")]
    [ProducesResponseType<UsuarioResposta>(StatusCodes.Status200OK)]
    [ProducesResponseType<UsuarioResposta>(StatusCodes.Status201Created)]
    [ProducesResponseType<Erro>(StatusCodes.Status400BadRequest)]
    [ProducesResponseType<Erro>(StatusCodes.Status401Unauthorized)]
    [ProducesResponseType<Erro>(StatusCodes.Status409Conflict)]
    public async Task<IActionResult> Salvar(string matricula, UsuarioCargaRequest req, CancellationToken ct)
    {
        var resultado = await usuarios.SalvarAsync(matricula, req, ct);

        return resultado.Status switch
        {
            StatusCadastro.Criado => CreatedAtAction(
                nameof(Buscar),
                new { matricula = resultado.Usuario!.Matricula },
                UsuarioResposta.De(resultado.Usuario)),
            StatusCadastro.Atualizado => Ok(UsuarioResposta.De(resultado.Usuario!)),
            StatusCadastro.UsuarioEmUso => Conflict(new Erro(resultado.Mensagem!)),
            _ => BadRequest(new Erro(resultado.Mensagem!))
        };
    }
}
