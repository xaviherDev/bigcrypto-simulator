# ADR 0001: Monolito modular

## Estado

Aceptada.

## Contexto

El TFM tiene un plazo reducido, un único equipo de desarrollo y un despliegue
PHP/MySQL administrado mediante Plesk. Aun así, contiene áreas funcionales con
responsabilidades distintas.

## Decisión

Se implementará un monolito modular con un solo despliegue y módulos separados
por negocio. Se usará Composer con autocarga PSR-4, sin framework backend.

## Consecuencias

Se simplifican desarrollo y despliegue sin renunciar a límites internos claros.
Los módulos podrán extraerse más adelante si existiera una necesidad real.

