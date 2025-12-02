#set page(paper: "a4", margin: 1in)
#set text(font: "Arial", lang: "en")

#align(center, text(17pt)[*Sample Product Datasheet*])
#align(center)[Generated System]
#align(center)[#datetime.today().display()]

= Series Information
*Voltage:* 5V \
*Notes:* Example notes for this series.

= Specifications

#table(
  columns: (1fr, 1fr),
  [*Part Number*], [*Value*],
  
  [Part A], [10uH],
  
  [Part B], [22uH],
  
  [Part C], [47uH],
  
)

= Additional Notes


- Note 1 about the series

- Note 2 about rating

- Note 3: Keep dry


= Product Image
#align(center)[
    #image("test.png", width: 5cm)
]