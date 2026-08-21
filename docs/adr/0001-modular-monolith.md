# ADR 0001: Monolito modular

## Estado

Aceptada.

## Contexto

El proyecto lo mantiene un equipo reducido y se despliega sobre un entorno
PHP/MySQL administrado mediante Plesk. Contiene áreas funcionales con
responsabilidades distintas, pero no necesita la complejidad operativa de
servicios distribuidos.

## Decisión

Se implementará un monolito modular con un solo despliegue y módulos separados
por negocio. Se usará Composer con autocarga PSR-4, sin framework backend.

## Consecuencias

Se simplifican desarrollo y despliegue sin renunciar a límites internos claros.
Los módulos podrán extraerse más adelante si existiera una necesidad real.
