using MatriculaService.Dominio;
using Microsoft.EntityFrameworkCore;

namespace MatriculaService.Dados;

/// <summary>
/// Banco do Serviço Acadêmico em SQLite: catálogo (disciplinas, turmas e vagas), alunos,
/// matrículas e a tabela de controle de idempotência. O arquivo fica num volume do Docker
/// e sobrevive a reinicializações.
/// </summary>
public sealed class AcademicoDbContext(DbContextOptions<AcademicoDbContext> options) : DbContext(options)
{
    public DbSet<Aluno> Alunos => Set<Aluno>();
    public DbSet<HistoricoAluno> Historicos => Set<HistoricoAluno>();
    public DbSet<Disciplina> Disciplinas => Set<Disciplina>();
    public DbSet<PreRequisito> PreRequisitos => Set<PreRequisito>();
    public DbSet<Turma> Turmas => Set<Turma>();
    public DbSet<MatriculaRealizada> Matriculas => Set<MatriculaRealizada>();
    public DbSet<ProtocoloProcessado> ProtocolosProcessados => Set<ProtocoloProcessado>();

    protected override void OnModelCreating(ModelBuilder b)
    {
        b.Entity<Aluno>(e =>
        {
            e.HasKey(a => a.Matricula);
            e.HasMany(a => a.Historico)
                .WithOne(h => h.Aluno)
                .HasForeignKey(h => h.AlunoMatricula);
        });

        b.Entity<Disciplina>(e =>
        {
            e.HasKey(d => d.Codigo);
            e.HasMany(d => d.PreRequisitos)
                .WithOne(p => p.Disciplina)
                .HasForeignKey(p => p.DisciplinaCodigo);
            e.HasMany(d => d.Turmas)
                .WithOne(t => t.Disciplina)
                .HasForeignKey(t => t.DisciplinaCodigo);
        });

        b.Entity<Turma>()
            .HasIndex(t => new { t.DisciplinaCodigo, t.Codigo, t.Semestre })
            .IsUnique();

        b.Entity<MatriculaRealizada>(e =>
        {
            e.HasIndex(m => new { m.AlunoMatricula, m.Semestre });
            e.HasOne(m => m.Turma).WithMany().HasForeignKey(m => m.TurmaId);
        });

        b.Entity<ProtocoloProcessado>().HasKey(p => p.Protocolo);
    }
}