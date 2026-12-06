SELECT id, email, name, lang FROM subscriber WHERE status = 'confirmed' AND email NOT IN (SELECT email FROM newsletterdelivery WHERE issue = ?) ORDER BY id
