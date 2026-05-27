#!/usr/bin/env python3
"""
Gera data/index-table.php a partir de uma planilha de indexadores.

Uso:
    python3 gerar-tabela.py caminho/para/icms_st_index.xlsx

A planilha deve ter a aba "index" com as colunas:
    id | uf_origem | uf_destino | Produto | index
"""
import sys
import pandas as pd

def main():
    if len(sys.argv) < 2:
        print("Uso: python3 gerar-tabela.py <planilha.xlsx>")
        sys.exit(1)

    caminho = sys.argv[1]
    df = pd.read_excel(caminho, sheet_name="index")
    df = df.dropna(subset=["id"]).copy()
    df["Produto"] = df["Produto"].astype(int)

    linhas = [
        "<?php",
        "/**",
        " * Tabela de indexadores ICMS-ST (gerada automaticamente).",
        ' * Chave: "UF_ORIGEM|UF_DESTINO|CODIGO_PRODUTO" => index (float).',
        " */",
        "",
        "if ( ! defined( 'ABSPATH' ) ) { exit; }",
        "",
        "return array(",
    ]
    for _, r in df.iterrows():
        chave = f"{r.uf_origem}|{r.uf_destino}|{int(r.Produto)}"
        linhas.append(f"    '{chave}' => {float(r['index'])!r},")
    linhas.append(");")

    saida = "data/index-table.php"
    with open(saida, "w", encoding="utf-8") as f:
        f.write("\n".join(linhas) + "\n")
    print(f"Gerado {saida} com {len(df)} combinações.")

if __name__ == "__main__":
    main()
