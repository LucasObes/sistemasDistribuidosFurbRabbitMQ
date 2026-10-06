using MatriculaService.Configuracao;
using MatriculaService.Models;
using MatriculaService.Servicos;
using Microsoft.AspNetCore.Http;
using Microsoft.AspNetCore.Mvc;

namespace MatriculaService.Controllers;

/// <summary>
/// Situação acadêmica dos alunos: histórico e pendência financeira, que as regras de
/// matrícula consultam. A identidade (nome, e-mail, senha) é do Serviço de Usuários.
/// </summary>
[ApiController]
[Route("api/alunos")]
[Tags("Alunos")]
public sealed class AlunosController(CadastroAcademico cadastro) : ControllerBase
{
    [HttpGet("{matricula}")]
    [EndpointSummary("Histórico e pendência financeira de um aluno")]
    [ProducesResponseType<AlunoAcademico>(StatusCodes.Status200OK)]
    [ProducesResponseType(StatusCodes.Status404NotFound)]
    public async Task<ActionResult<AlunoAcademico>> Buscar(string matricula, CancellationToken ct) =>
        await cadastro.BuscarAlunoAsync(matricula, ct) is { } aluno ? Ok(aluno) : NotFound();

    [HttpPut("{matricula}")]
    [TokenAdmin]
    [EndpointSummary("Cria ou atualiza a situação acadêmica de um aluno do Serviço de Usuários (exige X-Admin-Token)")]
    [ProducesResponseType<AlunoAcademico>(StatusCodes.Status200OK)]
    [ProducesResponseType<AlunoAcademico>(StatusCodes.Status201Created)]
    [ProducesResponseType<Erro>(StatusCodes.Status400BadRequest)]
    [ProducesResponseType<Erro>(StatusCodes.Status401Unauthorized)]
    [ProducesResponseType<Erro>(StatusCodes.Status404NotFound)]
    [ProducesResponseType<Erro>(StatusCodes.Status503ServiceUnavailable)]
    public async Task<IActionResult> Salvar(string matricula, AlunoRequest req, CancellationToken ct)
    {
        var resultado = await cadastro.SalvarAlunoAsync(matricula, req, ct);

        return this.Responder(resultado, $"/api/alunos/{resultado.Valor?.Matricula}");
    }
}
