using MatriculaService.Dados;
using MatriculaService.Models;
using MatriculaService.Servicos;
using Microsoft.AspNetCore.Http;
using Microsoft.AspNetCore.Mvc;

namespace MatriculaService.Controllers;

/// <summary>
/// Turmas do semestre, com horário e vagas. É o que a grade semanal do Portal desenha.
/// As vagas são informativas: a regra SEM_VAGA é aplicada no consumo da mensagem.
/// </summary>
[ApiController]
[Route("api/turmas")]
[Tags("Catálogo")]
public sealed class TurmasController(CatalogoAcademico catalogo) : ControllerBase
{
    [HttpGet]
    [EndpointSummary("Turmas do semestre, com horário e vagas disponíveis")]
    [ProducesResponseType<IReadOnlyList<TurmaCatalogo>>(StatusCodes.Status200OK)]
    public async Task<ActionResult<IReadOnlyList<TurmaCatalogo>>> Listar(
        [FromQuery] string? semestre, CancellationToken ct) =>
        Ok(await catalogo.TurmasAsync(semestre ?? DadosIniciais.Semestre, ct));

    [HttpGet("{disciplina}/{turma}")]
    [EndpointSummary("Uma turma do semestre")]
    [ProducesResponseType<TurmaCatalogo>(StatusCodes.Status200OK)]
    [ProducesResponseType(StatusCodes.Status404NotFound)]
    public async Task<ActionResult<TurmaCatalogo>> Buscar(
        string disciplina, string turma, [FromQuery] string? semestre, CancellationToken ct) =>
        await catalogo.TurmaAsync(disciplina, turma, semestre ?? DadosIniciais.Semestre, ct) is { } encontrada
            ? Ok(encontrada)
            : NotFound();
}
