

# Housing_4_Raajje — Global Page (Public Site) Feature Checklist

## 1. Global Chrome (Present on Every Screen)
- [ ] **Top Navigation Bar**: Brand logo/wordmark ("Housing_4_Raajje") linking to Home.
- [ ] **Island Quick Filters**: Toggle buttons for All / Malé / Hulhumalé / Villingili.
- [ ] **Global Search Input**: Free-text property search bar across the whole site.
- [ ] **"List Properties" Button**: Primary landlord acquisition entry point.
- [ ] **User Avatar Menu**: Account dropdown (Profile, Dashboard, Settings, Logout) for authenticated users.
- [ ] **Mobile Hamburger Menu**: Collapsible menu for small screens (Home, Search, Property Detail, List Property, Login, Register).
- [ ] **Preview / Role Banner**: Amber banner stating "You are currently viewing the public site in preview mode" with a "Return to Dashboard" button (for internal staff/landlords testing the public view).
- [ ] **Floating Account Dock**: Persistent bottom-right circular button expanding to Quick Access (Home, Search, Property Detail, List Your Property, My Dashboard, Viewing Schedule, Settings, Logout).
- [ ] **Global Footer**: Brand block ("Housing_4_Raajje — Enterprise · Maldives"), Quick Links, Legal (Privacy, Terms, Cookies), Contact Info (info@housing4raajje.com, +960 333-4444, Orchid Magu, Malé), and platform status indicators.

## 2. Home Page Modules
- [ ] **Hero Search Module**: Headline ("Discover Premium Living in the Maldives"), subheadline, and inline search form (District selector, Room count selector, Max rent input in MVR, Search button).
- [ ] **Featured Properties Module**: "Handpicked" section header, "View All" link, and a responsive grid of 3 property cards (Photo, "Available Now" badge, Island badge, Title, Monthly Rent MVR, Beds/Baths/Sqft).
- [ ] **Landlord Acquisition Module**: Dark full-width CTA band ("Are you a landlord?"), enterprise-grade positioning copy, and "List Your Property" button.
- [ ] **Branch Footprint Module**: Three branch cards showing physical presence (Malé Headquarters, Hulhumalé Hub, Villingili Office) with descriptions, addresses, and branch-specific phone numbers.
- [ ] **Why Choose Us Module**: Value proposition band highlighting "Automated Management" and "Global Exposure".
- [ ] **Map Teaser Module**: "Explore the Islands" section with a static/semi-interactive map preview and "Launch Full Map" CTA.

## 3. Search Results Page Modules
- [ ] **Search Sidebar (Filters)**: Sticky desktop sidebar (top grid on mobile) with Location checkboxes (Malé, Hulhumalé, Villingili), Max Budget slider (MVR 5,000–100,000), Room count button group, Lease term dropdown, and "Reset all filters" button.
- [ ] **Results Header**: Page title ("Available Properties"), dynamic result count (e.g., "Showing 6 of 148 results"), recency indicator, and Sort control (Recently Added / Price Low→High / Price High→Low).
- [ ] **Property Listing Cards**: List-format cards showing Image (with Verified/New badge), Location pill, Title, Review score block (numeric + qualitative + count), Star rating, Distance from center, Feature tags (Free cancellation, No prepayment), Room details, Pricing (original vs. discounted), Scarcity messaging ("Only 2 rooms left"), and Actions (Request Tour, View Details, Save/Bookmark).
- [ ] **Pagination**: Page numbers, prev/next chevrons, current page highlight, and disabled boundary states.

## 4. Property Detail Page Modules
- [ ] **Property Gallery**: Large hero image with "Available Now" / "Verified" badges, four surrounding thumbnails, and a "+12 More" overlay triggering a full gallery view.
- [ ] **Property Header**: Status badges, Property name, Location (e.g., Hulhumalé Phase II), and Listing reference number (e.g., Ref: HC-402-2024).
- [ ] **Key Stats Strip**: Four stat blocks displaying Monthly Rent (MVR), Deposit (Months), Bedrooms, and Bathrooms.
- [ ] **About / Description**: Long-form, marketing-tailored property description paragraph.
- [ ] **Property Amenities**: Icon + label chips (e.g., High-Speed Internet, Central AC, Covered Parking, Private Gym, 24/7 Security, Infinity Pool, Elevator Access).
- [ ] **Reviews & Ratings**: Aggregate rating (e.g., 4.9/5 + count), "Write a Review" button, and individual review cards (Avatar, Name, Stars, Date, "Verified Tenant" badge, Review body, "View All" link).
- [ ] **Location & Neighborhood**: Map preview with pulsing property pin, zoom controls, distance overlay, "Full Map" link, and Nearby amenities grid (School, Hospital, Mall, Ferry with distances).
- [ ] **Lease Management & Payment Schedule**: Table showing payment plan (Installment name, Due date, Amount in MVR, Status pill: Pending/Upcoming).
- [ ] **Digital Sign-Off Module**: Title, instruction copy, Cryptographic Contract Hash (SHA-256) display, "Sign Contract" button, and "Download Terms" button with verification icon.
- [ ] **Action Card (Sticky Right Rail)**: Price display + lease minimum, Primary actions (Submit Application, Request Viewing), Next Viewing Slot info, Property Owner block (Anonymized ID, Institutional Grade badge, Escrow-protected note), Engagement stats (Views, Favorites), and Share row.

## 5. Tenant-Facing Capabilities (Public/Pre-Auth)
- [ ] Browse and search all listed properties with dynamic filtering (island, budget, rooms, lease term).
- [ ] Sort results by recency or price.
- [ ] Save/bookmark properties for later.
- [ ] View full property details (gallery, amenities, reviews, map, neighborhood).
- [ ] See transparent pricing, deposit requirements, and payment schedules.
- [ ] View next available viewing slots and request a viewing.
- [ ] Submit a rental application and digitally sign contracts (with hash verification).
- [ ] Write reviews (post-lease as a Verified Tenant).
- [ ] Share properties externally or contact Housing_4_Raajje via footer/branch cards.

## 6. Landlord-Facing Capabilities (Public/Pre-Auth)
- [ ] Access dedicated "List Your Property" entry points (Header, Home CTA, Floating Dock).
- [ ] Read enterprise-grade management messaging (automation, global exposure).
- [ ] Utilize "Return to Dashboard" shortcut when viewing the public site in preview mode.
- [ ] Access "My Dashboard", "Viewing Schedule", Settings, and Logout via the floating dock.

***

*Note: This checklist is strictly for the **Global Public Page**. All internal authenticated portals (Owner Dashboard, Client Portal, Staff Verification Queue, Admin RBAC) are documented separately in their respective folders as planned.*

Let me know if you want to tweak any of these bullet points, or if you want to move on to drafting the Data Dictionary or Use Cases next!