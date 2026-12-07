"""
Narzędzie CLI do podglądu i porównywania rekomendacji grupowych MovieMatch ML.
Działa przeciwko działającemu mikroserwisowi (domyślnie http://127.0.0.1:8001)
lub bezpośrednio lokalnie z flagą --local (przez FastAPI TestClient, bez startowania uvicorn).

Przykłady użycia:
  .venv/bin/python show_group_recommendations.py 1 2 3
  .venv/bin/python show_group_recommendations.py 1 2 3 --mode any --limit 8
  .venv/bin/python show_group_recommendations.py 1 2 3 --compare
  .venv/bin/python show_group_recommendations.py 1 2 3 --genres 4 15 --mean-weight 0.55
  .venv/bin/python show_group_recommendations.py 1 2 3 --local
"""

from __future__ import annotations

import argparse
import json
import os
import sys
import time
import urllib.error
import urllib.request

from db import get_connection
from recommender import GENRE_PL_MAP


def call_group_endpoint(url: str, body: dict, use_local: bool = False) -> tuple[dict, float]:
    t0 = time.perf_counter()
    if use_local:
        from fastapi.testclient import TestClient
        from app import app

        with TestClient(app) as client:
            resp = client.post("/ml/groups/recommend", json=body)
            elapsed_ms = (time.perf_counter() - t0) * 1000.0
            if resp.status_code != 200:
                raise RuntimeError(f"HTTP {resp.status_code} (local): {resp.text}")
            return resp.json(), elapsed_ms

    encoded = json.dumps(body).encode("utf-8")
    req = urllib.request.Request(
        f"{url}/ml/groups/recommend",
        data=encoded,
        method="POST",
        headers={"Accept": "application/json", "Content-Type": "application/json"},
    )
    try:
        with urllib.request.urlopen(req, timeout=5) as resp:
            data = json.loads(resp.read().decode("utf-8"))
    except urllib.error.HTTPError as exc:
        err_body = exc.read().decode("utf-8", errors="replace")
        raise RuntimeError(f"HTTP {exc.code} z {url}: {err_body}") from exc
    except urllib.error.URLError as exc:
        raise RuntimeError(f"Nie można połączyć z mikroserwisem ML ({url}): {exc.reason}") from exc
    elapsed_ms = (time.perf_counter() - t0) * 1000.0
    return data, elapsed_ms


def fetch_display_metadata(
    user_ids: list[int],
    movie_ids: list[int],
) -> tuple[dict[int, dict], dict[int, dict]]:
    users_map: dict[int, dict] = {}
    movies_map: dict[int, dict] = {}

    with get_connection() as conn:
        with conn.cursor() as cur:
            if user_ids:
                u_ph = ", ".join(["%s"] * len(user_ids))
                cur.execute(
                    f"SELECT id, username, rated_movies_count FROM users WHERE id IN ({u_ph})",
                    user_ids,
                )
                for row in cur.fetchall():
                    users_map[int(row["id"])] = row

            if movie_ids:
                m_ph = ", ".join(["%s"] * len(movie_ids))
                cur.execute(
                    f"""
                    SELECT m.id, m.title, m.release_year, m.runtime, m.vote_average,
                           GROUP_CONCAT(g.name ORDER BY g.name SEPARATOR ', ') AS genres
                    FROM movies m
                    LEFT JOIN movie_genres mg ON mg.movie_id = m.id
                    LEFT JOIN genres g ON g.id = mg.genre_id
                    WHERE m.id IN ({m_ph})
                    GROUP BY m.id, m.title, m.release_year, m.runtime, m.vote_average
                    """,
                    movie_ids,
                )
                for row in cur.fetchall():
                    movies_map[int(row["id"])] = row

    return users_map, movies_map


def translate_genres(raw: str | None) -> str:
    if not raw:
        return "—"
    parts = [GENRE_PL_MAP.get(g.strip(), g.strip()) for g in raw.split(",") if g.strip()]
    return ", ".join(parts[:2])


def print_table(
    title_banner: str,
    resp: dict,
    elapsed_ms: float,
    user_ids: list[int],
    users_map: dict[int, dict],
    movies_map: dict[int, dict],
) -> None:
    line = "═" * 104
    thin = "─" * 104

    cold_set = set(resp.get("cold_start_user_ids") or [])
    members_desc = []
    for uid in user_ids:
        u = users_map.get(uid)
        uname = u["username"] if u else f"id={uid}"
        rcnt = int(u["rated_movies_count"]) if u else 0
        tag = " [brak profilu]" if uid in cold_set else ""
        members_desc.append(f"{uname} (id={uid}, ocen={rcnt}{tag})")

    print(f"\n{line}")
    print(f"  {title_banner}")
    print(f"  Grupa ({resp.get('group_size', len(user_ids))}): {', '.join(members_desc)}")
    print(
        f"  Tryb obejrzanych: {resp.get('exclude_seen_mode')}  |  "
        f"mean_weight={resp.get('mean_weight')}  |  "
        f"Źródło: {resp.get('source')}  |  Czas: {elapsed_ms:.1f} ms"
    )
    print(line)

    items = resp.get("items") or []
    if not items:
        print("  Brak dostępnych rekomendacji dla tej grupy przy wybranych filtrach.")
        print(f"{line}\n")
        return

    print(f"  {'#':<3} {'Grupa':<6} {'Min':<5} {'Tytuł (Rok)':<32} {'Gatunki':<18} {'Widzieli':<16} {'Osoby (%)'}")
    print(thin)

    for rank, item in enumerate(items, start=1):
        mid = int(item["movie_id"])
        m = movies_map.get(mid, {})
        title = str(m.get("title") or f"Film #{mid}")
        year = m.get("release_year")
        title_year = f"{title} ({year})" if year else title
        if len(title_year) > 31:
            title_year = title_year[:28] + "..."

        genres_pl = translate_genres(m.get("genres"))
        if len(genres_pl) > 17:
            genres_pl = genres_pl[:14] + "..."

        seen_entries = item.get("seen_by") or []
        if seen_entries:
            seen_names = []
            for entry in seen_entries:
                suid = int(entry["user_id"])
                su = users_map.get(suid)
                label = (su["username"][:6] if su else f"#{suid}")
                if entry.get("rating") is not None:
                    label += f"({entry['rating']:.1f})"
                seen_names.append(label)
            seen_str = ", ".join(seen_names)
            if len(seen_str) > 15:
                seen_str = f"{len(seen_entries)}/{resp.get('group_size', len(user_ids))} osób"
        else:
            seen_str = "nikt"

        member_scores = item.get("member_scores") or {}
        if member_scores:
            score_parts = []
            for uid in user_ids:
                if str(uid) in member_scores:
                    u = users_map.get(uid)
                    short_name = (u["username"][:5] if u else f"#{uid}")
                    score_parts.append(f"{short_name}:{member_scores[str(uid)]}%")
            scores_str = " ".join(score_parts)
        else:
            scores_str = "—"

        min_m = f"{item['min_member_match']}%" if item.get("min_member_match") is not None else "—"
        print(
            f"  {rank:<3} {item['match_percent']:<3}%   {min_m:<5} "
            f"{title_year:<32} {genres_pl:<18} {seen_str:<16} {scores_str}"
        )

    print(thin)
    print(f"  Przykładowy powód (#1): {items[0].get('reason', '—')}")
    print(f"{line}\n")


def main() -> None:
    parser = argparse.ArgumentParser(description="Podgląd i porównanie rekomendacji grupowych MovieMatch ML")
    parser.add_argument("user_ids", type=int, nargs="+", help="Lista ID użytkowników w grupie (np. 1 2 3)")
    parser.add_argument("--limit", type=int, default=6, help="Liczba rekomendacji (domyślnie 6)")
    parser.add_argument(
        "--mode",
        choices=["smart", "any", "all"],
        default="smart",
        help="Tryb obejrzanych filmów (domyślnie smart)",
    )
    parser.add_argument(
        "--mean-weight",
        type=float,
        default=0.55,
        help="Waga średniej grupy 0.0–1.0 (domyślnie 0.55; 1.0 = czysta średnia/bańka)",
    )
    parser.add_argument("--genres", type=int, nargs="*", default=[], help="Opcjonalne ID gatunków (genres.id)")
    parser.add_argument("--exclude", type=int, nargs="*", default=[], help="Opcjonalne ID wykluczonych filmów")
    parser.add_argument(
        "--compare",
        action="store_true",
        help="Porównaj 3 warianty: czysta średnia (bańka), kompromis smart, kompromis any (tylko nowe)",
    )
    parser.add_argument(
        "--local",
        action="store_true",
        help="Uruchom bezpośrednio przez FastAPI TestClient zamiast łączyć się po HTTP",
    )
    parser.add_argument(
        "--url",
        default=os.getenv("ML_SERVICE_URL", "http://127.0.0.1:8001").rstrip("/"),
        help="Adres mikroserwisu ML (domyślnie http://127.0.0.1:8001)",
    )
    args = parser.parse_args()

    unique_ids = list(dict.fromkeys(args.user_ids))

    if args.compare:
        scenarios = [
            ("WARIANT 1: Kompromis (Blended 55/45) · tryb SMART", {"exclude_seen_mode": "smart", "mean_weight": 0.55}),
            ("WARIANT 2: Kompromis (Blended 55/45) · tryb ANY (nikt nie widział)", {"exclude_seen_mode": "any", "mean_weight": 0.55}),
            ("WARIANT 3: Czysta średnia / bańka (100/0) · tryb SMART", {"exclude_seen_mode": "smart", "mean_weight": 1.0}),
        ]
    else:
        scenarios = [
            ("MovieMatch ML — Rekomendacje grupowe", {"exclude_seen_mode": args.mode, "mean_weight": args.mean_weight}),
        ]

    runs: list[tuple[str, dict, float]] = []
    all_movie_ids: set[int] = set()

    try:
        for banner, overrides in scenarios:
            body = {
                "user_ids": unique_ids,
                "excluded_movie_ids": args.exclude,
                "genre_ids": args.genres,
                "limit": args.limit,
                **overrides,
            }
            resp, elapsed_ms = call_group_endpoint(args.url, body, use_local=args.local)
            runs.append((banner, resp, elapsed_ms))
            for item in resp.get("items") or []:
                all_movie_ids.add(int(item["movie_id"]))
    except RuntimeError as exc:
        print(f"BŁĄD: {exc}", file=sys.stderr)
        sys.exit(1)

    users_map, movies_map = fetch_display_metadata(unique_ids, sorted(all_movie_ids))
    for banner, resp, elapsed_ms in runs:
        print_table(banner, resp, elapsed_ms, unique_ids, users_map, movies_map)


if __name__ == "__main__":
    main()
