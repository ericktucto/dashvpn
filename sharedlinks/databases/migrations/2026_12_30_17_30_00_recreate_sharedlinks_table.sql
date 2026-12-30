-- Borra y crea la tabla: solo se pierden links de 15 minutos, y así se eliminan
-- las claves privadas acumuladas.
DROP TABLE sharedlinks;
CREATE TABLE sharedlinks
(
    slug     CHAR(32)     NOT NULL PRIMARY KEY,
    app      VARCHAR(50)  NOT NULL,
    name     VARCHAR(100) NOT NULL,
    contents TEXT         NOT NULL,
    qr       BOOLEAN      NOT NULL DEFAULT 0,
    otp      CHAR(6)      NOT NULL,
    exp      TIMESTAMP    NOT NULL
);
VACUUM;
