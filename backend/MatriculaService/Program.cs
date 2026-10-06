using System.Text.Json.Serialization;
using MatriculaService.Api;
using MatriculaService.Catalogo;
using MatriculaService.Configuracao;
using MatriculaService.Dados;
using MatriculaService.Dominio;
using MatriculaService.Mensageria;
using MatriculaService.Usuarios;
using Microsoft.EntityFrameworkCore;
using Microsoft.Extensions.Options;
using StackExchange.Redis;

var builder = WebApplication.CreateBuilder(args);

// As variáveis de ambiente (docker-compose / .env) sobrescrevem o appsettings.json
builder.Services.Configure<RabbitMqOptions>(builder.Configuration.GetSection("RabbitMQ"));
builder.Services.Configure<RabbitMqOptions>(builder.Configuration);
builder.Services.Configure<RedisOptions>(builder.Configuration.GetSection("Redis"));
builder.Services.Configure<RedisOptions>(builder.Configuration);

builder.Services.AddDbContext<AcademicoDbContext>(opt =>
    opt.UseSqlite(builder.Configuration.GetConnectionString("Academico") ?? "Data Source=academico.db"));
builder.Services.AddScoped<ProcessadorMatricula>();

builder.Services.AddSingleton<IConnectionMultiplexer>(sp =>
    ConnectionMultiplexer.Connect(sp.GetRequiredService<IOptions<RedisOptions>>().Value.ParaStackExchange()));
builder.Services.AddSingleton<CatalogoAcademico>();

// Identidade do aluno: buscada no Serviço de Usuários na primeira solicitação dele
builder.Services.AddHttpClient<UsuariosClient>(http =>
{
    http.BaseAddress = new Uri(
        (builder.Configuration["USUARIOS_API_URL"] ?? "http://localhost:5081").TrimEnd('/') + "/");
    http.Timeout = TimeSpan.FromSeconds(5);
});

builder.Services.AddSingleton<RabbitMqConnection>();
builder.Services.AddSingleton<PublicadorEventos>();

// Os hosted services sobem antes do Kestrel: a API só atende com o banco já criado.
builder.Services.AddHostedService<DadosIniciais>();
builder.Services.AddHostedService<ConsumidorSolicitacoes>();

builder.Services.ConfigureHttpJsonOptions(opt =>
    opt.SerializerOptions.Converters.Add(new JsonStringEnumConverter()));
builder.Services.AddOpenApi();

var app = builder.Build();

app.MapOpenApi();
app.MapGet("/health", () => TypedResults.Ok(new { status = "ok" })).ExcludeFromDescription();
app.MapCatalogoEndpoints();

await app.RunAsync();
