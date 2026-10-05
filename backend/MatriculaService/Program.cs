using MatriculaService.Configuracao;
using MatriculaService.Dados;
using MatriculaService.Dominio;
using MatriculaService.Mensageria;
using Microsoft.EntityFrameworkCore;

var builder = Host.CreateApplicationBuilder(args);

// As variáveis de ambiente (docker-compose / .env) sobrescrevem o appsettings.json
builder.Services.Configure<RabbitMqOptions>(builder.Configuration.GetSection("RabbitMQ"));
builder.Services.Configure<RabbitMqOptions>(builder.Configuration);
builder.Services.Configure<AcademicoOptions>(builder.Configuration.GetSection("Academico"));
builder.Services.Configure<AcademicoOptions>(builder.Configuration);

// Banco in-memory: os dados vivem só enquanto o serviço roda.
// Para trocar por um banco real, só esta linha muda.
builder.Services.AddDbContext<AcademicoDbContext>(opt => opt.UseInMemoryDatabase("academico"));
builder.Services.AddScoped<ProcessadorMatricula>();

builder.Services.AddSingleton<RabbitMqConnection>();
builder.Services.AddSingleton<PublicadorEventos>();

builder.Services.AddHostedService<DadosIniciais>();
builder.Services.AddHostedService<ConsumidorSolicitacoes>();

var host = builder.Build();
await host.RunAsync();