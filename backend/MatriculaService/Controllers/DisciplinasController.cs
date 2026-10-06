using MatriculaService.Dados;
using MatriculaService.Models;
using MatriculaService.Servicos;
using Microsoft.AspNetCore.Http;
using Microsoft.AspNetCore.Mvc;

namespace MatriculaService.Controllers;

/// <summary>
/// Disciplinas do catálogo. Consulta síncrona do Portal (seção 1.2 do documento: a
/// listagem continua síncrona, só a efetivação da matrícula passa pelo RabbitMQ).
/// </summary>
[ApiController]
[Route("api/disciplinas")]
[Tags("Catálogo")]
public sealed class DisciplinasController(CatalogoAcademico catalogo) : ControllerBase
{
    [HttpGet]
    [EndpointSummary("Todas as disciplinas, com créditos, área e pré-requisitos")]
    [ProducesResponseType<IReadOnlyList<DisciplinaCatalogo>>(StatusCodes.Status200OK)]
    public async Task<ActionResult<IReadOnlyList<DisciplinaCatalogo>>> Listar(CancellationToken ct) =>
        Ok(await catalogo.DisciplinasAsync(ct));

    [HttpGet("{codigo}")]
    [EndpointSummary("Uma disciplina e as turmas dela no semestre")]
    [ProducesResponseType<DisciplinaComTurmas>(StatusCodes.Status200OK)]
    [ProducesResponseType(StatusCodes.Status404NotFound)]
    public async Task<ActionResult<DisciplinaComTurmas>> Buscar(
        string codigo, [FromQuery] string? semestre, CancellationToken ct) =>
        await catalogo.DisciplinaAsync(codigo, semestre ?? DadosIniciais.Semestre, ct) is { } disciplina
            ? Ok(disciplina)
            : NotFound();
}
