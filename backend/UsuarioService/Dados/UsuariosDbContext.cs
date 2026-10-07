using Microsoft.EntityFrameworkCore;
using UsuarioService.Dominio;

namespace UsuarioService.Dados;

/// <summary>Banco SQLite do Serviço de Usuários. O arquivo fica num volume do Docker.</summary>
public sealed class UsuariosDbContext(DbContextOptions<UsuariosDbContext> options) : DbContext(options)
{
    public DbSet<Usuario> Usuarios => Set<Usuario>();

    protected override void OnModelCreating(ModelBuilder b)
    {
        b.Entity<Usuario>(e =>
        {
            e.HasIndex(u => u.Login).IsUnique();
            e.HasIndex(u => u.Matricula).IsUnique();
            e.Property(u => u.Login).HasMaxLength(32);
            e.Property(u => u.Matricula).HasMaxLength(64);
            e.Property(u => u.Email).HasMaxLength(254);
        });
    }
}
