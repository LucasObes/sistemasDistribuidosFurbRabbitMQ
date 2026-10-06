using Microsoft.AspNetCore.Identity;
using Microsoft.EntityFrameworkCore;
using UsuarioService.Api;
using UsuarioService.Dados;
using UsuarioService.Dominio;

var builder = WebApplication.CreateBuilder(args);

builder.Services.AddDbContext<UsuariosDbContext>(opt =>
    opt.UseSqlite(builder.Configuration.GetConnectionString("Usuarios") ?? "Data Source=data/usuarios.db"));
builder.Services.AddSingleton<IPasswordHasher<Usuario>, PasswordHasher<Usuario>>();

// Sobe antes do Kestrel: a API só atende com o banco já criado.
builder.Services.AddHostedService<DadosIniciais>();

builder.Services.AddOpenApi();

var app = builder.Build();

app.MapOpenApi();
app.MapGet("/health", () => TypedResults.Ok(new { status = "ok" })).ExcludeFromDescription();
app.MapUsuariosEndpoints();

await app.RunAsync();
