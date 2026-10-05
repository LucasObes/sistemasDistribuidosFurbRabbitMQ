# Build
FROM mcr.microsoft.com/dotnet/sdk:10.0 AS build
WORKDIR /src

# Copia só o csproj primeiro: o restore fica em cache enquanto as dependências não mudam
COPY MatriculaService.csproj .
RUN dotnet restore

COPY . .
RUN dotnet publish -c Release -o /app --no-restore

# Runtime
# Imagem "runtime" e não "aspnet": o serviço não expõe HTTP, só consome e publica no broker
FROM mcr.microsoft.com/dotnet/runtime:10.0 AS final
WORKDIR /app

COPY --from=build /app .

# Não roda como root
USER $APP_UID

ENTRYPOINT ["dotnet", "MatriculaService.dll"]