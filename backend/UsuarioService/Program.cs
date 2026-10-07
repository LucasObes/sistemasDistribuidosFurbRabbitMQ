using Microsoft.AspNetCore.Identity;
using Microsoft.EntityFrameworkCore;
using UsuarioService.Dados;
using UsuarioService.Dominio;
using UsuarioService.Servicos;

var builder = WebApplication.CreateBuilder(args);

builder.Services.AddDbContext<UsuariosDbContext>(opt =>
    opt.UseSqlite(builder.Configuration.GetConnectionString("Usuarios") ?? "Data Source=data/usuarios.db"));
builder.Services.AddSingleton<IPasswordHasher<Usuario>, PasswordHasher<Usuario>>();
builder.Services.AddScoped<UsuariosServico>();

// Sobe antes do Kestrel: a API só atende com o banco já criado.
builder.Services.AddHostedService<InicializadorBanco>();

// API em MVC: Controllers/ recebem o HTTP, Servicos/ têm as regras e Models/ os contratos.
builder.Services.AddControllers();
builder.Services.AddOpenApi();

var app = builder.Build();

app.MapOpenApi();
app.MapControllers();

await app.RunAsync();
