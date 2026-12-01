"""
Proste narzędzie CLI do podglądu rekomendacji z działającego mikroserwisu ML (http://127.0.0.1:8001).
Pobiera rekomendacje z FastAPI i uzupełnia tytuły/metadane z MariaDB, wyświetlając czytelną tabelę.

Użycie:
  .venv/bin/python show_recommendations.py 3
  .venv/bin/python show_recommendations.py 2 --limit 10 --recompute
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

GENRE_PL = {
    "Action": "Akcja",
    "Adventure": "Przygodowy",
    "Animation": "Animacja",
    "Comedy": "Komedia",
    "Crime": "Kryminał",
    "Documentary": "Dokumentalny",
    "Drama": "Dramat",
    "Family": "Familijny",
    "Fantasy": "Fantasy",
    "History": "Historyczny",
    "Horror": "Horror",
    "Music": "Muzyczny",
    "Mystery": "Tajemnica",
    "Romance": "Romans",
    "Science Fiction": "Sci-Fi",
    "TV Movie": "Film TV",
    "Thriller": "Thriller",
    "War": "Wojenny",
    "Western": "Western",
}


def http_json(url: str, method: str = "GET") -> tuple[dict, float]:
    req = urllib.request.Request(url, method=method, headers={"Accept": "application/json"})
    t0 = time.perf_counter()
    try:
        with urllib.request.urlopen(req, timeout=5) as resp:
            data = json.loads(resp.read().decode("utf-8"))
    except urllib.error.HTTPError as exc:
        body = exc.read().decode("utf-8", errors="replace")
        raise RuntimeError(f"HTTP {exc.code} z {url}: {body}") from exc
    except urllib.error.URLError as exc:
        raise RuntimeError(f"Nie można połączyć z mikroserwisem ML ({url}): {exc.reason}") from exc
    elapsed_ms = (time.perf_counter() - t0) * 1000.0
    return data, elapsed_ms


def fetch_display_data(user_id: int, movie_ids: list[int]) -> tuple[dict | None, list[dict], dict[int, dict]]:
    with get_connection() as conn:
        with conn.cursor() as cur:
            cur.execute(
                "SELECT id, username, rated_movies_count FROM users WHERE id = %s LIMIT 1",
                (user_id,),
            )
            user_row = cur.fetchone()

            cur.execute(
                """
                SELECT m.title, m.release_year, r.rating
                FROM ratings r
                JOIN movies m ON m.id = r.movie_id
                WHERE r.user_id = %s
                ORDER BY r.rating DESC, r.updated_at DESC
                LIMIT 5
                """,
                (user_id,),
            )
            top_ratings = list(cur.fetchall())

            movies_map: dict[int, dict] = {}
            if movie_ids:
                placeholders = ", ".join(["%s"] * len(movie_ids))
                cur.execute(
                    f"""
                    SELECT m.id, m.title, m.release_year, m.runtime, m.director, m.vote_average,
                           GROUP_CONCAT(g.name ORDER BY g.name SEPARATOR ', ') AS genres
                    FROM movies m
                    LEFT JOIN movie_genres mg ON mg.movie_id = m.id
                    LEFT JOIN genres g ON g.id = mg.genre_id
                    WHERE m.id IN ({placeholders})
                    GROUP BY m.id, m.title, m.release_year, m.runtime, m.director, m.vote_average
                    """,
                    movie_ids,
                )
                for row in cur.fetchall():
                    movies_map[int(row["id"])] = row

    return user_row, top_ratings, movies_map


def translate_genres(raw: str | None) -> str:
    if not raw:
        return "—"
    parts = [GENRE_PL.get(g.strip(), g.strip()) for g in raw.split(",") if g.strip()]
    return ", ".join(parts[:3])


def main() -> None:
    parser = argparse.ArgumentParser(description="Czytelny podgląd rekomendacji MovieMatch ML dla użytkownika")
    parser.add_argument("user_id", type=int, help="ID użytkownika w bazie MariaDB (np. 1–5)")
    parser.add_argument("--limit", type=int, default=5, help="Liczba rekomendacji do wyświetlenia (domyślnie 5)")
    parser.add_argument("--recompute", action="store_true", help="Najpierw przelicz wektor przez POST /recompute")
    parser.add_argument(
        "--url",
        default=os.getenv("ML_SERVICE_URL", "http://127.0.0.1:8001").rstrip("/"),
        help="Adres mikroserwisu ML (domyślnie http://127.0.0.1:8001)",
    )
    args = parser.parse_args()

    try:
        if args.recompute:
            recomp, recomp_ms = http_json(f"{args.url}/ml/users/{args.user_id}/recompute", method="POST")
            print(f"[recompute] OK w {recomp_ms:.1f} ms -> {recomp}")

        rec_resp, rec_ms = http_json(f"{args.url}/ml/users/{args.user_id}/recommend?limit={args.limit}")
    except RuntimeError as exc:
        print(f"BŁĄD: {exc}", file=sys.stderr)
        sys.exit(1)

    items = rec_resp.get("items") or []
    movie_ids = [int(i["movie_id"]) for i in items]
    user_row, top_ratings, movies_map = fetch_display_data(args.user_id, movie_ids)

    username = user_row["username"] if user_row else f"ID {args.user_id} (brak konta)"
    rated_cnt = int(user_row["rated_movies_count"]) if user_row else 0
    source = rec_resp.get("source", "?")

    line = "═" * 84
    thin = "─" * 84
    print(f"\n{line}")
    print(f"  MovieMatch ML  |  Użytkownik: {username} (id={args.user_id}, ocen={rated_cnt})")
    print(f"  Źródło profilu: {source}  |  Czas odpowiedzi HTTP: {rec_ms:.1f} ms")
    print(line)

    if top_ratings:
        rated_summary = " · ".join(f"{r['title']} ({float(r['rating']):.1f})" for r in top_ratings)
        print(f"  Najwyżej ocenione: {rated_summary}")
        print(thin)

    if not items:
        print("  Brak dostępnych rekomendacji (wszystkie filmy zostały ocenione lub odrzucone).")
        print(f"{line}\n")
        return

    print(f"  {'#':<3} {'Dopas.':<7} {'Tytuł (Rok)':<36} {'Gatunki':<22} {'Czas'}")
    print(thin)
    for rank, item in enumerate(items, start=1):
        mid = int(item["movie_id"])
        m = movies_map.get(mid, {})
        title = str(m.get("title") or f"Film #{mid}")
        year = m.get("release_year")
        title_year = f"{title} ({year})" if year else title
        if len(title_year) > 35:
            title_year = title_year[:32] + "..."
        genres_pl = translate_genres(m.get("genres"))
        if len(genres_pl) > 21:
            genres_pl = genres_pl[:18] + "..."
        runtime = f"{m['runtime']} min" if m.get("runtime") else "—"
        match_str = f"{item['match_percent']}%"
        print(f"  {rank:<3} {match_str:<7} {title_year:<36} {genres_pl:<22} {runtime}")

    print(thin)
    print(f"  Powód: {items[0].get('reason', '—')}")
    print(f"{line}\n")


if __name__ == "__main__":
    main()
