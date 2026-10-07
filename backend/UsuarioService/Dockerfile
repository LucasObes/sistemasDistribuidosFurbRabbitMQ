# Build
FROM mcr.microsoft.com/dotnet/sdk:10.0 AS build
WORKDIR /src

# Copia só o csproj primeiro: o restore fica em cache enquanto as dependências não mudam
COPY UsuarioService.csproj .
RUN dotnet restore

COPY . .
RUN dotnet publish -c Release -o /app --no-restore

# Runtime
FROM mcr.microsoft.com/dotnet/aspnet:10.0 AS final
WORKDIR /app

COPY --from=build /app .

# Pasta do banco SQLite. O volume montado aqui herda o dono, e o serviço não roda como root.
RUN mkdir -p /app/data && chown $APP_UID /app/data

EXPOSE 8080

USER $APP_UID

ENTRYPOINT ["dotnet", "UsuarioService.dll"]
