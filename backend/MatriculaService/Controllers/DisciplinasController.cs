using MatriculaService.Configuracao;
using MatriculaService.Dominio;
using MatriculaService.Models;
using MatriculaService.Servicos;
using Microsoft.AspNetCore.Http;
using Microsoft.AspNetCore.Mvc;

namespace MatriculaService.Controllers;

/// <summary>
/// Disciplinas do catálogo. A consulta é síncrona para o Portal (seção 1.2 do documento:
/// a listagem continua síncrona, só a efetivação da matrícula passa pelo RabbitMQ). A
/// escrita é da carga de dados e exige o token de administração.
/// </summary>
[ApiController]
[Route("api/disciplinas")]
[Tags("Catálogo")]
public sealed class DisciplinasController(CatalogoAcademico catalogo, CadastroAcademico cadastro) : ControllerBase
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
        await catalogo.DisciplinaAsync(codigo, semestre ?? Calendario.SemestrePadrao, ct) is { } disciplina
            ? Ok(disciplina)
            : NotFound();

    [HttpPut("{codigo}")]
    [TokenAdmin]
    [EndpointSummary("Cria ou atualiza uma disciplina (exige X-Admin-Token)")]
    [ProducesResponseType<DisciplinaCatalogo>(StatusCodes.Status200OK)]
    [ProducesResponseType<DisciplinaCatalogo>(StatusCodes.Status201Created)]
    [ProducesResponseType<Erro>(StatusCodes.Status400BadRequest)]
    [ProducesResponseType<Erro>(StatusCodes.Status401Unauthorized)]
    public async Task<IActionResult> Salvar(string codigo, DisciplinaRequest req, CancellationToken ct)
    {
        var resultado = await cadastro.SalvarDisciplinaAsync(codigo, req, ct);

        return this.Responder(resultado, $"/api/disciplinas/{resultado.Valor?.Codigo}");
    }
}
