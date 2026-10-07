using Microsoft.AspNetCore.Mvc;

namespace MatriculaService.Controllers;

/// <summary>Usado pelo Docker e pelos scripts para saber se a API está no ar.</summary>
[ApiController]
[Route("health")]
[ApiExplorerSettings(IgnoreApi = true)]
public sealed class HealthController : ControllerBase
{
    [HttpGet]
    public IActionResult Get() => Ok(new { status = "ok" });
}
