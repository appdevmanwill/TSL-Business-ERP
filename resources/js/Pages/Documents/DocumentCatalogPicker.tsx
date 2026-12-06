import React, { useEffect, useId, useState } from "react";
import axios from "axios";

export type CatalogItem = { id: number; sku: string; name: string; type: "product" | "service"; price_minor?: number | null };

export default function DocumentCatalogPicker({ type, selected, onSelect, onClear }: {
  type: string;
  selected: string;
  onSelect: (item: CatalogItem) => void;
  onClear: () => void;
}) {
  const id = useId();
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState("");
  const [result, setResult] = useState<{ query: string; items: CatalogItem[]; error: boolean } | null>(null);
  const term = query.trim();

  useEffect(() => {
    if (!open || term.length < 2) return;
    const controller = new AbortController();
    const timer = window.setTimeout(() => {
      axios.get<{ items: CatalogItem[] }>("/documents/catalog/search", {
        params: { q: term, type },
        signal: controller.signal,
        headers: { Accept: "application/json" },
      }).then(({ data }) => {
        if (!controller.signal.aborted) setResult({ query: term, items: data.items, error: false });
      }).catch(() => {
        if (!controller.signal.aborted) setResult({ query: term, items: [], error: true });
      });
    }, 300);
    return () => {
      window.clearTimeout(timer);
      controller.abort();
    };
  }, [open, term, type]);

  function close() {
    setOpen(false);
    setQuery("");
    setResult(null);
  }

  return (
    <div className="form-group">
      {selected && <div>{selected}</div>}
      <div className="row">
        <button type="button" className="btn btn-secondary" aria-expanded={open} aria-controls={id}
          onClick={() => open ? close() : setOpen(true)}>
          {selected ? "Change catalog item" : "Find catalog item"}
        </button>
        {selected && <button type="button" className="btn btn-secondary" onClick={() => { onClear(); close(); }}>Unlink catalog item</button>}
      </div>
      <div id={id} hidden={!open}>
        {open && <>
          <label htmlFor={id + "-search"}>Search by SKU or name</label>
          <input autoFocus type="search" id={id + "-search"} value={query} maxLength={100} onChange={(event) => setQuery(event.target.value)}
            onKeyDown={(event) => { if (event.key === "Enter") event.preventDefault(); if (event.key === "Escape") close(); }} />
          <div role="status">
            {term.length < 2 ? "Enter at least two characters." : result?.query !== term ? "Searching the catalog…" :
              result.error ? "Catalog search is unavailable. Change the search or enter the item description below." :
                result.items.length === 0 ? "No active catalog items found." : ""}
          </div>
          {result?.query === term && result.items.length > 0 &&
            <ul className="document-catalog-results">
              {result.items.map((item) => (
                <li key={item.id}><button type="button" className="btn btn-secondary" onClick={() => { onSelect(item); close(); }}>
                  {item.sku} · {item.name}
                </button></li>
              ))}
            </ul>}
        </>}
      </div>
    </div>
  );
}
