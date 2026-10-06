using MatriculaService.Catalogo;
using MatriculaService.Dados;

namespace MatriculaService.Api;

/// <summary>
/// Consultas síncronas do Portal (seção 1.2 do documento: a listagem das turmas continua
/// síncrona, só a efetivação da matrícula passa pelo RabbitMQ).
/// </summary>
public static class CatalogoEndpoints
{
    public static IEndpointRouteBuilder MapCatalogoEndpoints(this IEndpointRouteBuilder app)
    {
        var api = app.MapGroup("/api").WithTags("Catálogo");

        api.MapGet("/disciplinas", async (CatalogoAcademico catalogo, CancellationToken ct) =>
                TypedResults.Ok(await catalogo.DisciplinasAsync(ct)))
            .WithSummary("Todas as disciplinas, com créditos, área e pré-requisitos");

        api.MapGet("/disciplinas/{codigo}", async Task<IResult> (
                    string codigo, string? semestre, CatalogoAcademico catalogo, CancellationToken ct) =>
                await catalogo.DisciplinaAsync(codigo, semestre ?? DadosIniciais.Semestre, ct) is { } disciplina
                    ? TypedResults.Ok(disciplina)
                    : TypedResults.NotFound())
            .WithSummary("Uma disciplina e as turmas dela no semestre");

        api.MapGet("/turmas", async (string? semestre, CatalogoAcademico catalogo, CancellationToken ct) =>
                TypedResults.Ok(await catalogo.TurmasAsync(semestre ?? DadosIniciais.Semestre, ct)))
            .WithSummary("Turmas do semestre, com horário e vagas disponíveis");

        api.MapGet("/turmas/{disciplina}/{turma}", async Task<IResult> (
                    string disciplina, string turma, string? semestre, CatalogoAcademico catalogo,
                    CancellationToken ct) =>
                await catalogo.TurmaAsync(disciplina, turma, semestre ?? DadosIniciais.Semestre, ct) is { } encontrada
                    ? TypedResults.Ok(encontrada)
                    : TypedResults.NotFound())
            .WithSummary("Uma turma do semestre");

        return app;
    }
}
