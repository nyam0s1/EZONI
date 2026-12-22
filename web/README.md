# 🌾 Ezoni Farm ERP

A Digital Operating System for Modern Agriculture

EZONI Farm is a Farm Management System designed to bring the daily operations of livestock and crop farming into one place. It replaces manual record-keeping with a central dashboard for animals, farm supplies, produce, sales, and expenses.

🌐 [Open EZONI Farm](https://ezoni-farm.vercel.app/)

### Repository layout

The repository is a monorepo with one `main` branch:

* `web/`: this web application (PHP, deployed to Vercel).
* `android/`: the native Kotlin/Jetpack Compose client.

Deploying the web app requires the Vercel project's **Root Directory** to be set
to `web`.

📸 System Previews

1. The Command Center (Dashboard)

An overview of active animals, low-stock alerts, and daily revenue.

2. Financial Intelligence

Income, recorded input costs, and profit or loss summaries, with date filters to review past performance.

----

🚀 Key Features

🐄 Smart Livestock Tracking

* Animal Records: Keeps names, species, breeds, dates of birth, and mother records together.
* Batch & Tagging: Supports individual tagging (e.g., COW-001) or batch management for flocks (e.g., FLOCK-A).
* Status History: Tracks animals as active, sick or isolated, deceased, or sold, with a history of changes.

🌱 Stock & Produce Management

* Farm Supplies: Records feed, medicine, and other inputs as they are stocked and used.
* Harvests & Sales: Tracks produce quantities, harvests, customer sales, and revenue.
* Low-Stock Alerts: Highlights supplies and produce that reach their chosen minimum levels.

💰 Financial Engine

* Income & Expenses: Compares sales revenue with recorded restocking costs to show profit or loss for a selected period.
* Visual Reports: Shows income trends over custom date ranges.
* Transaction History: Keeps sales and supply costs available for review.

🔐 Access & Accountability

* Admin & User Access: Separate roles for managing the system and handling day-to-day farm work.
* Activity History: Records changes to animals, stock, produce, and user accounts, including who made them and when.
* Account Management: Admins can approve new users and manage access.

📱 Web & Android

* Mobile-Friendly Design: The familiar dark interface adapts to computers and smartphones.
* Android App: Currently being tested, bringing the same live farm system to Android.
* Live Records: An internet connection is needed to sign in and work with farm records. The Android offline preview shows layouts only.
* Native API: The Android client uses the versioned JSON API documented in [API.md](API.md).

----

👨‍💻 Author

Ian Nyamosi

Role: Full-Stack Developer & System Architect

[LinkedIn Profile](https://www.linkedin.com/in/ian-nyamosii/)


*Built with ❤️ and PHP in Nairobi, Kenya.*
