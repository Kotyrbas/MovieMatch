// Dane demonstracyjne z database/seed_sample.sql. Identyfikatory to movies.id i genres.id.
const surveyDemoMovies = [
  {
    id: 1, title: "Interstellar", releaseYear: 2014,
    genreIds: ["2", "7", "15"], posterPath: "/yQvGrMoipbRoddT0ZR8tPoR7NfX.jpg",
  },
  {
    id: 2, title: "Inception", releaseYear: 2010,
    genreIds: ["1", "5", "15"], posterPath: "/xlaY2zyzMfkhk0HSC5VUwzoZPU1.jpg",
  },
  {
    id: 3, title: "The Avengers", releaseYear: 2012,
    genreIds: ["1", "2", "15"], posterPath: "/RYMX2wcKCBAr24UyPD7xwmjaTn.jpg",
  },
  {
    id: 4, title: "The Dark Knight", releaseYear: 2008,
    genreIds: ["1", "5", "17"], posterPath: "/qJ2tW6WMUDux911r6m7haRef0WH.jpg",
  },
  {
    id: 5, title: "Avatar", releaseYear: 2009,
    genreIds: ["1", "2", "15"], posterPath: "/gKY6q7SjCkAU6FqvqWybDYgUKIF.jpg",
  },
  {
    id: 6, title: "Deadpool", releaseYear: 2016,
    genreIds: ["1", "2", "4"], posterPath: "/3E53WEZJqP6aM84D8CckXx4pIHw.jpg",
  },
  {
    id: 7, title: "Avengers: Infinity War", releaseYear: 2018,
    genreIds: ["1", "2", "15"], posterPath: "/7WsyChQLEftFiDOVTGkv3hFpyyt.jpg",
  },
  {
    id: 8, title: "Fight Club", releaseYear: 1999,
    genreIds: ["7", "17"], posterPath: "/jSziioSwPVrOy9Yow3XhWIBDjq1.jpg",
  },
  {
    id: 9, title: "The Shawshank Redemption", releaseYear: 1994,
    genreIds: ["5", "7"], posterPath: "/9cqNxx0GxF0bflZmeSMuL5tnGzr.jpg",
  },
  {
    id: 10, title: "Pulp Fiction", releaseYear: 1994,
    genreIds: ["4", "5", "17"], posterPath: "/vQWk5YBFWF4bZaofAbv0tShwBvQ.jpg",
  },
  {
    id: 11, title: "Forrest Gump", releaseYear: 1994,
    genreIds: ["4", "7", "14"], posterPath: "/saHP97rTPS5eLmrLQEcANmKrsFl.jpg",
  },
  {
    id: 12, title: "Guardians of the Galaxy", releaseYear: 2014,
    genreIds: ["1", "2", "15"], posterPath: "/r7vmZjiyZw9rpJMQJdXpjgiCOk9.jpg",
  },
  {
    id: 13, title: "Harry Potter and the Philosopher's Stone", releaseYear: 2001,
    genreIds: ["2", "9"], posterPath: "/wuMc08IPKEatf9rnMNXvIDxqP4W.jpg",
  },
  {
    id: 14, title: "Avengers: Endgame", releaseYear: 2019,
    genreIds: ["1", "2", "15"], posterPath: "/jtDv3lCnST0fZRvdYFwR5CVwK2x.jpg",
  },
  {
    id: 15, title: "The Matrix", releaseYear: 1999,
    genreIds: ["1", "15"], posterPath: "/dXNAPwY7VrqMAo51EKhhCJfaGb5.jpg",
  },
  {
    id: 16, title: "Iron Man", releaseYear: 2008,
    genreIds: ["1", "2", "15"], posterPath: "/78lPtwv72eTNqFW9COBYI0dWDJa.jpg",
  },
  {
    id: 17, title: "Django Unchained", releaseYear: 2012,
    genreIds: ["7", "19"], posterPath: "/7oWY8VDWW7thTzWh3OKYRkWUlD5.jpg",
  },
  {
    id: 18, title: "The Lord of the Rings: The Fellowship of the Ring", releaseYear: 2001,
    genreIds: ["1", "2", "9"], posterPath: "/6oom5QYQ2yQTMJIbnvbkBL9cHo6.jpg",
  },
  {
    id: 19, title: "Joker", releaseYear: 2019,
    genreIds: ["5", "7", "17"], posterPath: "/udDclJoHjfjb8Ekgsd4FDteOkCU.jpg",
  },
  {
    id: 20, title: "Titanic", releaseYear: 1997,
    genreIds: ["7", "14"], posterPath: "/9xjZS2rlVxm8SFx8kPC3aIGCOYQ.jpg",
  },
  {
    id: 41, title: "The Lord of the Rings: The Return of the King", releaseYear: 2003,
    genreIds: ["1", "2", "9"], posterPath: "/rCzpDGLbOoPwLjy3OAm5NUPOTrC.jpg",
  },
  {
    id: 42, title: "The Wolf of Wall Street", releaseYear: 2013,
    genreIds: ["4", "5", "7"], posterPath: "/kW9LmvYHAaS9iA0tHmZVq8hQYoq.jpg",
  },
  {
    id: 43, title: "Shutter Island", releaseYear: 2010,
    genreIds: ["7", "13", "17"], posterPath: "/nrmXQ0zcZUL8jFLrakWc90IR8z9.jpg",
  },
  {
    id: 44, title: "Avengers: Age of Ultron", releaseYear: 2015,
    genreIds: ["1", "2", "15"], posterPath: "/4ssDuvEDkSArWEdyBl2X5EHvYKU.jpg",
  },
  {
    id: 45, title: "The Dark Knight Rises", releaseYear: 2012,
    genreIds: ["1", "5", "17"], posterPath: "/hr0L2aueqlP2BYUblTTjmtn0hw4.jpg",
  },
  {
    id: 46, title: "Inglourious Basterds", releaseYear: 2009,
    genreIds: ["7", "17", "18"], posterPath: "/aupnPtagH9JVBuMrGEanf4iqXEQ.jpg",
  },
  {
    id: 47, title: "The Lord of the Rings: The Two Towers", releaseYear: 2002,
    genreIds: ["1", "2", "9"], posterPath: "/5VTN0pR8gcqV3EPUHHfMGnJYN9L.jpg",
  },
  {
    id: 48, title: "Mad Max: Fury Road", releaseYear: 2015,
    genreIds: ["1", "2", "15"], posterPath: "/ulcAi4dKpAjHwYGS08vNyx9H6I9.jpg",
  },
  {
    id: 49, title: "Captain America: Civil War", releaseYear: 2016,
    genreIds: ["1", "2", "15"], posterPath: "/rAGiXaUfPzY7CDEyNKUofk3Kw2e.jpg",
  },
  {
    id: 50, title: "Harry Potter and the Chamber of Secrets", releaseYear: 2002,
    genreIds: ["2", "9"], posterPath: "/sdEOH0992YZ0QSxgXNIGLq1ToUi.jpg",
  },
];
