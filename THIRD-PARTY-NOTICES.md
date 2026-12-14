# Dependency and license notices

The CRM source is distributed under AGPL-3.0 (LICENSE). The runtime archive includes its license and must not include installation-specific records or a copy of the Native tree.

The application depends on PHP (including mysqli/mysqlnd and JSON), MariaDB, and compatible Freedom Shop Native source supplied independently by the operator. Test tooling additionally uses Python 3, the PHP CLI/FPM and disposable database tooling. Those separate projects retain their own licenses and notices. For Freedom Shop, see the [upstream license](https://github.com/ach1992/freedom-shop/blob/main/LICENSE) and [upstream notices](https://github.com/ach1992/freedom-shop/blob/main/THIRD-PARTY-NOTICES.md). Do not relicense third-party materials or omit required notices when redistributing them.

The Owner workspace includes a locally embedded SVG subset of [Lucide Icons](https://lucide.dev/) 1.89.0, taken from upstream revision [e284334dbe0a2d4ec1d6656f829b9c86355b9d8a](https://github.com/lucide-icons/lucide/tree/e284334dbe0a2d4ec1d6656f829b9c86355b9d8a), matching Nodrix's selected icon family. SVG geometry is upstream; presentation uses the shared 20px, 1.8 stroke treatment. The ISC notice and the MIT notice for Feather-derived icons are included in [src/third-party/Lucide-LICENSE.txt](src/third-party/Lucide-LICENSE.txt), which ships with the managed runtime.

No Composer or npm dependency bundle, Native checkout, third-party binary or full icon library is included in the CRM runtime archive. Review newly introduced dependencies and their obligations before distribution.
