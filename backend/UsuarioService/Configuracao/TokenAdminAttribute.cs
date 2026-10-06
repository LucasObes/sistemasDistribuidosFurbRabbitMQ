using System.Security.Cryptography;
using System.Text;
using Microsoft.AspNetCore.Mvc;
using Microsoft.AspNetCore.Mvc.Filters;
using UsuarioService.Models;

namespace UsuarioService.Configuracao;

/// <summary>
/// Protege os endpoints de administração: a requisição precisa do cabeçalho
/// <c>X-Admin-Token</c> igual à variável <c>ADMIN_TOKEN</c> (o <c>ADMIN_API_TOKEN</c> do .env).
/// Sem a variável, esses endpoints ficam desligados. Cadastro e login do Portal continuam abertos.
/// </summary>
[AttributeUsage(AttributeTargets.Class | AttributeTargets.Method)]
public sealed class TokenAdminAttribute : Attribute, IAuthorizationFilter
{
    public const string Cabecalho = "X-Admin-Token";

    public void OnAuthorization(AuthorizationFilterContext context)
    {
        var esperado = context.HttpContext.RequestServices.GetRequiredService<IConfiguration>()["ADMIN_TOKEN"];

        if (string.IsNullOrEmpty(esperado))
        {
            context.Result = new ObjectResult(new Erro("Escrita desligada: defina ADMIN_TOKEN no serviço."))
            {
                StatusCode = StatusCodes.Status403Forbidden
            };
            return;
        }

        var recebido = context.HttpContext.Request.Headers[Cabecalho].ToString();

        // Compara os hashes: tempo constante e sem revelar o tamanho do token
        if (!CryptographicOperations.FixedTimeEquals(
                SHA256.HashData(Encoding.UTF8.GetBytes(recebido)),
                SHA256.HashData(Encoding.UTF8.GetBytes(esperado))))
        {
            context.Result = new UnauthorizedObjectResult(new Erro($"Cabeçalho {Cabecalho} ausente ou inválido."));
        }
    }
}
