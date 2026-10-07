using MatriculaService.Models;
using MatriculaService.Servicos;
using Microsoft.AspNetCore.Http;
using Microsoft.AspNetCore.Mvc;

namespace MatriculaService.Controllers;

internal static class RespostasEscrita
{
    /// <summary>Criado vira 201, atualizado 200 e as falhas viram 400, 404 ou 503 com a mensagem.</summary>
    public static IActionResult Responder<T>(this ControllerBase controller, ResultadoEscrita<T> resultado, string local)
        where T : class =>
        resultado.Status switch
        {
            StatusEscrita.Criado => controller.Created(local, resultado.Valor),
            StatusEscrita.Atualizado => controller.Ok(resultado.Valor),
            StatusEscrita.NaoEncontrado => controller.NotFound(new Erro(resultado.Mensagem!)),
            StatusEscrita.Indisponivel => controller.StatusCode(
                StatusCodes.Status503ServiceUnavailable, new Erro(resultado.Mensagem!)),
            _ => controller.BadRequest(new Erro(resultado.Mensagem!))
        };
}
