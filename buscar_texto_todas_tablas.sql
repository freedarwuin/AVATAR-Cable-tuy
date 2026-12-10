USE [bdtelview];
GO

-- Busca el texto indicado en todas las columnas de tipo texto de las tablas de usuario.
DECLARE @SearchValue NVARCHAR(100) = N'Internet';
DECLARE @SearchPattern NVARCHAR(202) = N'%' + @SearchValue + N'%';
DECLARE @SQL NVARCHAR(MAX) = N'';

SELECT @SQL += N'
BEGIN TRY
    IF EXISTS (
        SELECT 1
        FROM ' + QUOTENAME(s.name) + N'.' + QUOTENAME(t.name) + N'
        WHERE CAST(' + QUOTENAME(c.name) + N' AS NVARCHAR(MAX)) LIKE @SearchPattern
    )
    BEGIN
        SELECT N''' + REPLACE(s.name + N'.' + t.name, N'''', N'''''') + N''' AS [Tabla],
               N''' + REPLACE(c.name, N'''', N'''''') + N''' AS [Columna],
               *
        FROM ' + QUOTENAME(s.name) + N'.' + QUOTENAME(t.name) + N'
        WHERE CAST(' + QUOTENAME(c.name) + N' AS NVARCHAR(MAX)) LIKE @SearchPattern;
    END
END TRY
BEGIN CATCH
    -- Se omiten errores de tablas/columnas individuales para continuar la búsqueda.
END CATCH;
'
FROM sys.columns AS c
JOIN sys.tables AS t ON c.object_id = t.object_id
JOIN sys.schemas AS s ON t.schema_id = s.schema_id
WHERE c.system_type_id IN (167, 175, 231, 239);

EXEC sys.sp_executesql
    @SQL,
    N'@SearchPattern NVARCHAR(202)',
    @SearchPattern = @SearchPattern;
GO
