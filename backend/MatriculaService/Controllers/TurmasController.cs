using MatriculaService.Configuracao;
using MatriculaService.Dominio;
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
public sealed class TurmasController(CatalogoAcademico catalogo, CadastroAcademico cadastro) : ControllerBase
{
    [HttpGet]
    [EndpointSummary("Turmas do semestre, com horário e vagas disponíveis")]
    [ProducesResponseType<IReadOnlyList<TurmaCatalogo>>(StatusCodes.Status200OK)]
    public async Task<ActionResult<IReadOnlyList<TurmaCatalogo>>> Listar(
        [FromQuery] string? semestre, CancellationToken ct) =>
        Ok(await catalogo.TurmasAsync(semestre ?? Calendario.SemestrePadrao, ct));

    [HttpGet("{disciplina}/{turma}")]
    [EndpointSummary("Uma turma do semestre")]
    [ProducesResponseType<TurmaCatalogo>(StatusCodes.Status200OK)]
    [ProducesResponseType(StatusCodes.Status404NotFound)]
    public async Task<ActionResult<TurmaCatalogo>> Buscar(
        string disciplina, string turma, [FromQuery] string? semestre, CancellationToken ct) =>
        await catalogo.TurmaAsync(disciplina, turma, semestre ?? Calendario.SemestrePadrao, ct) is { } encontrada
            ? Ok(encontrada)
            : NotFound();

    [HttpPut("{disciplina}/{turma}")]
    [TokenAdmin]
    [EndpointSummary("Cria ou atualiza uma turma do semestre do corpo (exige X-Admin-Token)")]
    [ProducesResponseType<TurmaCatalogo>(StatusCodes.Status200OK)]
    [ProducesResponseType<TurmaCatalogo>(StatusCodes.Status201Created)]
    [ProducesResponseType<Erro>(StatusCodes.Status400BadRequest)]
    [ProducesResponseType<Erro>(StatusCodes.Status401Unauthorized)]
    [ProducesResponseType<Erro>(StatusCodes.Status404NotFound)]
    public async Task<IActionResult> Salvar(string disciplina, string turma, TurmaRequest req, CancellationToken ct)
    {
        var resultado = await cadastro.SalvarTurmaAsync(disciplina, turma, req, ct);
        var salva = resultado.Valor;

        return this.Responder(
            resultado,
            $"/api/turmas/{salva?.Disciplina}/{salva?.Turma}?semestre={Uri.EscapeDataString(salva?.Semestre ?? "")}");
    }
}
