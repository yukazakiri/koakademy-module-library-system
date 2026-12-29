---
name: library-operations
description: "Role-scoped guide for LibrarySystem MCP tools: catalog search, patron accounts, circulation desk, holds, fines, reading lists, and research integrity."
---

# LibrarySystem MCP Workflow

1. **All roles (Admin/Librarian, Faculty, Student):**
   - Use `library-search-catalog-tool` (with optional `include_citations: true`) and `module://library-system/catalog-summary` to search books and check availability.
   - Use `library-my-account-tool` for active loans, overdue status, holds, fines, and library clearance status.
   - Use `library-reading-lists-and-research-tool` to read published reading lists and search the campus research repository.
2. **Students & Faculty holds:** Use `library-manage-holds-tool` (`list`, `place`, `cancel`) strictly on your own account; confirm before placing or cancelling.
3. **Faculty reading lists:** Faculty may create and curate their own course reading lists via `library-reading-lists-and-research-tool`.
4. **Librarians & Admins:**
   - Start operational reviews with `library-circulation-overview-tool`.
   - Always run `preview_checkout` / `preview_checkin` on `library-circulation-desk-tool` before committing mutations with `confirm: true`.
   - Use `library-manage-catalog-tool` for ISBN lookups (`lookup_isbn`) and cataloging.
5. **Security & Privacy:** Never fabricate citations, availability, or fine balances. Patrons are strictly isolated to the active school.
