# Dependency and license notices

The CRM source is distributed under AGPL-3.0 (LICENSE). The runtime archive includes its license and must not include installation-specific records or a copy of the Native tree.

The application depends on PHP (including mysqli/mysqlnd and JSON), MariaDB, and compatible Freedom Shop Native source supplied independently by the operator. Test tooling additionally uses Python 3, the PHP CLI/FPM and disposable database tooling. Those separate projects retain their own licenses and notices. For Freedom Shop, see the [upstream license](https://github.com/ach1992/freedom-shop/blob/main/LICENSE) and [upstream notices](https://github.com/ach1992/freedom-shop/blob/main/THIRD-PARTY-NOTICES.md). Do not relicense third-party materials or omit required notices when redistributing them.

No Composer or npm dependency bundle, Native checkout, third-party binary or vendored library is included in the CRM runtime archive. Review newly introduced dependencies and their obligations before distribution.
