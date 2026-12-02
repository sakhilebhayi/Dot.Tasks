# Performance record (EA-5)

Measured on SQLite (the production database) with one board of 8,000 tasks (about 2,000 of them with one subtask), through
the real Livewire components with a throwaway database, on a laptop. Each figure is one render of the whole component, after
a warm-up.

| What | Before EA-5 | After EA-5 |
| --- | ---: | ---: |
| Board render (8,000 tasks, four columns) | 2,129 ms, 58 MB peak | **159 ms, 6 MB peak** |
| Board HTML sent | 558 KB | 558 KB (the first 100 cards of each column, as before) |
| The 20-second live check | a full reload of the view (about the render time above) | **0.6 ms**, and a reload only if something changed |
| List render (8,000 tasks, 400 rows drawn) | 2,535 ms, 59 MB peak | 2,491 ms, 58 MB peak |
| List HTML sent | 2,528 KB | 2,185 KB (every select sends one option, not the whole list) |

What changed:

- A board column loads only the cards it shows, plus one to know there are more, and the column counts come from one grouped
  query. Subtasks are counted in that query instead of loaded to be counted. The archived list shows the newest 200 and
  says how many there are.
- The page asks one small question every 20 seconds ("has anything on these tasks changed?", one aggregate query that renders
  nothing) and reloads itself only when the answer changes. It used to reload everything every 20 seconds, for every open
  board, list, calendar, timeline, My Day and team view.
- The list sends each cell select with only its chosen option. The full status, person and priority lists are written once in
  the page and fill a select the moment it is touched.
- The overdue rule sweep compares the date directly (so its index is used) and skips tasks the rule has already handled for
  their current due date. It used to read the same first 500 every five minutes and never reach the rest.

Not changed (open): the list view still loads every task on the board and groups them in PHP, so its render time is
unchanged. Fixing it needs a per-group limit across all five groupings and the sort options; that is a larger change than
this phase and is recorded as open in the final report. The team view already draws 30 at a time but also loads them all.
