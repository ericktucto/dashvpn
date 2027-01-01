-- Las firmas que ya crearon un link, para no aceptarlas otra vez mientras su hora
-- valga. Solo se guarda su hash.
CREATE TABLE signatures
(
    hash CHAR(64)  NOT NULL PRIMARY KEY,
    exp  TIMESTAMP NOT NULL
);
